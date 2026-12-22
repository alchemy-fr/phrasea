<?php

declare(strict_types=1);

namespace App\Elasticsearch;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use App\Attribute\AttributeInterface;
use App\Attribute\Type\AttributeTypeInterface;
use App\Attribute\Type\GeoPointAttributeType;
use App\Elasticsearch\AQL\AQLToESQuery;
use App\Elasticsearch\AQL\ConditionOperatorEnum;
use App\Elasticsearch\AQL\UnsupportedEvaluationException;
use App\Elasticsearch\BuiltInAttribute\AssetStatusBuiltInAttribute;
use App\Elasticsearch\BuiltInAttribute\BuiltInAttributeRegistry;
use App\Elasticsearch\BuiltInAttribute\CollectionBuiltInAttribute;
use App\Elasticsearch\BuiltInAttribute\CustomFilterQueryBuiltInAttributeInterface;
use App\Elasticsearch\BuiltInAttribute\CustomSortBuiltInAttributeInterface;
use App\Elasticsearch\BuiltInAttribute\DeletedBuiltInAttribute;
use App\Elasticsearch\BuiltInAttribute\DirectCollectionBuiltInAttribute;
use App\Elasticsearch\BuiltInAttribute\FileIdBuiltInAttribute;
use App\Elasticsearch\Facet\ContainsPattern;
use App\Elasticsearch\Facet\FacetValueMatcher;
use App\Elasticsearch\Facet\FacetValueResult;
use App\Elasticsearch\Geo\GeoCluster;
use App\Elasticsearch\Geo\GeoClusterResult;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetStatusEnum;
use App\Entity\Core\Collection;
use App\Entity\Core\Workspace;
use App\Entity\Core\WorkspaceItemPrivacyInterface;
use App\Entity\SavedSearch\SavedSearch;
use App\Repository\Core\CollectionRepository;
use App\Repository\SavedSearch\SavedSearchRepository;
use App\Security\Acl\AssetPermissionPreloader;
use App\Security\AssetAttributeFilterChecker;
use App\Security\AttributeFilterManager;
use App\Security\Voter\AbstractVoter;
use App\Service\Asset\AssetSortGroupMapper;
use App\Service\Vector\AssetSimilarityScorer;
use Elastica\Aggregation;
use Elastica\Index;
use Elastica\Query;
use Elastica\Result;
use Elastica\ResultSet;
use FOS\ElasticaBundle\Finder\PaginatedFinderInterface;
use FOS\ElasticaBundle\Paginator\FantaPaginatorAdapter;
use Pagerfanta\Pagerfanta;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class AssetSearch extends AbstractSearch
{
    final public const int MAX_GEO_CLUSTERS = 2000;
    final public const int MAX_FACET_SEARCH_LENGTH = 50;

    /**
     * Marks an order resolved from a saved search, whose fields may have disappeared since it was saved.
     */
    private const string OPT_SAVED_SORT = '_savedSearchSort';

    /**
     * Sorts on the values indexed in the workspaces of params.w only (any workspace when null),
     * minus the assets of the scopes of params.x (see HiddenAttributeScope): the others count as
     * missing (params.m, sorted last). Like a field sort, a multi-valued field sorts on its lowest
     * value in ascending order and on its highest one in descending order (doc values are sorted).
     */
    private const string RESTRICTED_SORT_VALUE = <<<'PAINLESS'
        String f = params.f;
        if (!doc.containsKey(f) || doc[f].size() == 0 || doc['workspaceId'].size() == 0) {
            return params.m;
        }
        String ws = doc['workspaceId'].value;
        if (params.w != null && !params.w.contains(ws)) {
            return params.m;
        }
        if (!params.x.isEmpty() && doc.containsKey('referenceCollectionPath.raw') && doc['referenceCollectionPath.raw'].size() > 0) {
            String path = doc['referenceCollectionPath.raw'].value;
            for (def s : params.x) {
                if (s.w != ws) {
                    continue;
                }
                boolean inScope = true;
                for (def p : s.p) {
                    if (path != p && !path.startsWith(p + '/')) {
                        inScope = false;
                        break;
                    }
                }
                if (inScope) {
                    return params.m;
                }
            }
        }
        def v = doc[f][params.asc ? 0 : doc[f].size() - 1];

        PAINLESS;

    private const string RESTRICTED_SORT_STRING_SCRIPT = self::RESTRICTED_SORT_VALUE.'return v;';

    private const string RESTRICTED_SORT_NUMBER_SCRIPT = self::RESTRICTED_SORT_VALUE.<<<'PAINLESS'
        if (params.k == 'd') {
            return v.toInstant().toEpochMilli();
        }
        if (params.k == 'b') {
            return v ? 1.0 : 0.0;
        }
        return v;
        PAINLESS;

    public function __construct(
        #[Autowire(service: 'fos_elastica.finder.asset')]
        private readonly PaginatedFinderInterface $finder,
        #[Autowire(service: 'fos_elastica.index.asset')]
        private readonly Index $index,
        private readonly AttributeFilterManager $attributeFilterManager,
        private readonly LoggerInterface $logger,
        private readonly AttributeSearch $attributeSearch,
        private readonly QueryStringParser $queryStringParser,
        private readonly FacetHandler $facetHandler,
        private readonly DeletedBuiltInAttribute $deletedBuiltInAttribute,
        private readonly AssetStatusBuiltInAttribute $assetStatusBuiltInAttribute,
        private readonly CollectionRepository $collectionRepository,
        private readonly SavedSearchRepository $savedSearchRepository,
        private readonly AssetSortGroupMapper $assetSortGroupMapper,
        private readonly BuiltInAttributeRegistry $builtInAttributeRegistry,
        private readonly AssetSimilarityScorer $assetSimilarityScorer,
        private readonly AssetAttributeFilterChecker $attributeFilterChecker,
        private readonly EsRequestRecorder $esRequestRecorder,
        private readonly AssetHighlight $assetHighlight,
        private readonly AssetPermissionPreloader $assetPermissionPreloader,
        private readonly FacetValueMatcher $facetValueMatcher,
    ) {
    }

    private function isScoreBasedCondition(string $condition): bool
    {
        foreach ($this->builtInAttributeRegistry->getAll() as $attribute) {
            if ($attribute instanceof CustomFilterQueryBuiltInAttributeInterface
                && $attribute->isScoreBasedQuery()
                && str_starts_with(ltrim($condition, "( \t\n\r"), $attribute::getKey())
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Returns the results, the facets, the ES query, the search timings and, for a `@similar`
     * search, the similarity score of each asset of the page by asset ID (null otherwise).
     *
     * The hits and the facets are two Elasticsearch requests. The facets one returns no hit: the
     * shard request cache answers it until the index changes, whatever the page and the sort of
     * the search, whereas a request returning hits is never cached. It is only sent when the
     * `facets` option asks for it (the first page of a search, whose facets are displayed).
     *
     * @param string[]             $groupIds
     * @param array<string, mixed> $options
     * @param bool                 $profile   whether Elasticsearch profiles the requests, returned in the timings
     * @param bool                 $withTotal false for a caller that only reads the page: without facets, the matching assets are
     *                                        then not counted, and the pager throws when asked for its number of results
     *
     * @return array{0: Pagerfanta<Asset>, 1: array<string, mixed>|null, 2: array<string, mixed>, 3: SearchTimings, 4: array<string, float>|null} the facets are null when not asked for
     */
    public function search(
        ?string $userId,
        array $groupIds,
        array $options = [],
        bool $profile = false,
        bool $withTotal = true,
    ): array {
        [$query, $maxLimit, $options, $criteria] = $this->buildQuery($userId, $groupIds, $options);
        [$limit, $page] = self::resolvePagination($options, $maxLimit);

        $groupByKey = $options['group'][0] ?? null;
        if (null !== $groupByKey && (!is_string($groupByKey) || !$this->isGroupableField($groupByKey, $options))) {
            throw new BadRequestHttpException(sprintf('Cannot group by "%s": it does not exist or you are not allowed to read it', is_scalar($groupByKey) ? $groupByKey : get_debug_type($groupByKey)));
        }

        $facetQuery = null;
        $deducedMissing = [];
        if (filter_var($options['facets'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $facetQuery = new Query($query->getQuery());
            $facetQuery->setSize(0);
            $facetQuery->setTrackTotalHits();
            $deducedMissing = [
                ...$this->facetHandler->addBuiltInFacets($facetQuery),
                ...$this->attributeSearch->buildFacets($facetQuery, $userId, $groupIds, $options),
            ];
        }

        // Without one, the total is counted by a request without hits, which the shard request cache can answer
        $totalQuery = $facetQuery;
        if (null === $totalQuery && $withTotal) {
            $totalQuery = new Query($query->getQuery());
            $totalQuery->setSize(0);
            $totalQuery->setTrackTotalHits();
        }
        // Counting every match keeps Elasticsearch from skipping the documents that cannot reach the page
        $query->setTrackTotalHits(false);

        $this->applySort($query, $options, null !== $criteria && $criteria->hasParam('must'));

        $highlight = $this->assetHighlight->create($criteria?->toArray());
        if (null !== $highlight) {
            $query->setHighlight($highlight);
        }

        // The assets are loaded from the database by their IDs
        $query->setSource(false);

        if ($profile) {
            $query->setParam('profile', true);
            $totalQuery?->setParam('profile', true);
        }

        /** @var FantaPaginatorAdapter<Asset> $hitsAdapter */
        $hitsAdapter = $this->finder->findPaginated($query)->getAdapter();
        $adapter = new SeparatelyCountedPager($hitsAdapter);
        // Without a locale, the query applied the attribute filter rules of the user as AssetVoter::READ does
        $rulesApplied = null === ($options['locale'] ?? null);
        $result = new Pagerfanta(new FilteredPager(function (Asset $asset) use ($userId, $groupIds, $rulesApplied): bool {
            if ($rulesApplied) {
                $this->attributeFilterChecker->markReadable($userId, $groupIds, [$asset->getId()]);
            }

            return $this->isGranted(AbstractVoter::READ, $asset);
        }, $adapter, $this->assetPermissionPreloader->preload(...)));
        $result->setMaxPerPage($limit);
        if ($page > 1) {
            $result->setAllowOutOfRangePages(true);
            $result->setCurrentPage($page);
        }
        [$totalResult, $timings] = $this->esRequestRecorder->record(function () use ($result, $totalQuery): ?ResultSet {
            // Force query to ensure adapter will run it just once.
            $this->executeSearch($result->getCurrentPageResults(...));

            return null !== $totalQuery ? $this->executeSearch(fn (): ResultSet => $this->index->search($totalQuery)) : null;
        });
        if (null !== $totalResult) {
            $adapter->setNbResults($totalResult->getTotalHits());
        }

        $facets = null;
        if (null !== $totalResult && null !== $facetQuery) {
            $facets = $this->facetHandler->normalizeBuckets($totalResult->getAggregations(), $deducedMissing, $totalResult->getTotalHits());
        }

        // The requests as the single one they amount to, for a technical user to replay
        $esQuery = $query->toArray();
        $esQuery['track_total_hits'] = true;
        if (null !== $facetQuery && [] !== $aggs = $facetQuery->toArray()['aggs'] ?? []) {
            $esQuery['aggs'] = $aggs;
        }

        if (null !== $groupByKey) {
            $this->assetSortGroupMapper->resolveSortGroups($result, $groupByKey);
        }

        $scores = null;
        if (null !== $referenceId = $this->assetSimilarityScorer->getReferenceAssetId($options['conditions'] ?? [])) {
            $scores = $this->assetSimilarityScorer->score($referenceId, array_map(
                static fn (Asset $asset): string => $asset->getId(),
                [...$result->getCurrentPageResults()],
            ));
        }

        return [$result, $facets, $esQuery, $timings, $scores];
    }

    /**
     * Iterates over the IDs of every asset matching the search, beyond the page size
     * and the result window of the paginated search, on a consistent snapshot of the index.
     *
     * Only the Elasticsearch ACL applies: the caller still has to check READ on each asset.
     * The sort options are ignored.
     *
     * @param string[]             $groupIds
     * @param array<string, mixed> $options
     *
     * @return \Generator<int, string[]> batches of asset IDs
     */
    public function iterateIds(
        ?string $userId,
        array $groupIds,
        array $options = [],
        int $batchSize = 500,
    ): \Generator {
        try {
            [$query] = $this->buildQuery($userId, $groupIds, $options);
        } catch (NoWorkspaceAllowedException) {
            return;
        }

        $query->setSize($batchSize);
        $query->setSource(false);
        $query->setSort(['_doc']);

        $scroll = $this->index->createSearch($query)->scroll('2m');
        try {
            foreach ($scroll as $resultSet) {
                $ids = array_map(static fn (Result $result): string => (string) $result->getId(), $resultSet->getResults());
                if (!empty($ids)) {
                    yield $ids;
                }
            }
        } finally {
            $scroll->clear();
        }
    }

    /**
     * Iterates over the IDs of every indexed asset of the workspace holding a value of the attribute
     * definition, on a consistent snapshot of the index.
     *
     * For the maintenance of the index only: no right applies (ACL, attribute filter rules, deletion,
     * quarantine), never expose it to a user. The definition is matched by its ID, which does not depend
     * on its type: the documents still indexed under a former type of the definition are found.
     *
     * @return \Generator<int, string[]> batches of asset IDs
     */
    public function iterateIdsByAttributeDefinition(string $workspaceId, string $definitionId, int $batchSize = 500): \Generator
    {
        $nestedQuery = new Query\Nested();
        $nestedQuery->setPath(AttributeInterface::VALUES_FIELD);
        $nestedQuery->setQuery(new Query\Term([AttributeInterface::VALUES_FIELD.'.definitionId' => $definitionId]));

        $boolQuery = new Query\BoolQuery();
        $boolQuery->addFilter(new Query\Term(['workspaceId' => $workspaceId]));
        $boolQuery->addFilter($nestedQuery);

        $query = new Query($boolQuery);
        $query->setSize($batchSize);
        $query->setSource(false);
        $query->setSort(['_doc']);

        $scroll = $this->index->createSearch($query)->scroll('2m');
        try {
            foreach ($scroll as $resultSet) {
                $ids = array_map(static fn (Result $result): string => (string) $result->getId(), $resultSet->getResults());
                if (!empty($ids)) {
                    yield $ids;
                }
            }
        } finally {
            $scroll->clear();
        }
    }

    /**
     * Among the given assets of the workspace, the IDs of those every reader of the workspace sees,
     * for a content shown to all of them alike whatever their own rights (e.g. the photo of a
     * person of an entity list): see createEveryReaderFilterQueries().
     *
     * @param string[] $assetIds
     *
     * @return string[]
     */
    public function getIdsVisibleToEveryReader(Workspace $workspace, array $assetIds): array
    {
        $assetIds = array_values(array_unique($assetIds));
        if (empty($assetIds)) {
            return [];
        }

        $boolQuery = new Query\BoolQuery();
        foreach ($this->createEveryReaderFilterQueries($workspace) as $filterQuery) {
            $boolQuery->addFilter($filterQuery);
        }
        $boolQuery->addFilter(new Query\Terms('_id', $assetIds));

        $query = new Query($boolQuery);
        $query->setSource(false);
        $query->setSize(count($assetIds));

        return array_map(
            static fn (Result $result): string => (string) $result->getId(),
            $this->index->search($query)->getResults(),
        );
    }

    /**
     * The counterpart of createBaseFilterQueries() for every reader of the workspace at once,
     * none of them in particular: the assets of the workspace that are accepted, not deleted,
     * open to every reader of the workspace (to anyone, anonymous users included, when the
     * workspace is public) and matched by every attribute filter rule of the workspace, whoever
     * it targets.
     *
     * @return Query\AbstractQuery[]
     */
    public function createEveryReaderFilterQueries(Workspace $workspace): array
    {
        $options = ['userId' => null, 'groupIds' => []];

        $filterQueries = [
            ...$this->createWorkspaceFilterQueries($workspace),
            new Query\Range('privacy', [
                'gte' => $workspace->isPublic() ? WorkspaceItemPrivacyInterface::PUBLIC : WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE,
            ]),
        ];

        $conditions = $this->attributeFilterManager->getWorkspaceConditions($workspace->getId());
        if (null !== $rulesQuery = $this->buildRuleSetQuery([$workspace->getId() => $conditions], $options)) {
            $filterQueries[] = $rulesQuery;
        }

        return $filterQueries;
    }

    /**
     * The assets of the workspace that are accepted and not deleted, whatever their rights: for a
     * processing made on behalf of the workspace, not of a user.
     *
     * @return Query\AbstractQuery[]
     */
    public function createWorkspaceFilterQueries(Workspace $workspace): array
    {
        $options = ['userId' => null, 'groupIds' => []];

        return [
            new Query\Term(['workspaceId' => $workspace->getId()]),
            $this->deletedBuiltInAttribute->createFilterQuery(false, ConditionOperatorEnum::EQUALS, $options),
            $this->assetStatusBuiltInAttribute->createFilterQuery(AssetStatusEnum::Accepted, ConditionOperatorEnum::EQUALS, $options),
        ];
    }

    /**
     * Clusters the geolocated assets matching the search on a tile grid.
     *
     * @param string[]                                                         $groupIds
     * @param string                                                           $field     the geo point attribute key (e.g. "location_geo-point_s")
     * @param int                                                              $precision the tile zoom level (0-29)
     * @param array{top: float, left: float, bottom: float, right: float}|null $bounds    the area to cluster, the whole world when null
     * @param array<string, mixed>                                             $options
     */
    public function geoClusters(
        ?string $userId,
        array $groupIds,
        string $field,
        int $precision,
        ?array $bounds,
        array $options = [],
    ): GeoClusterResult {
        try {
            $fieldInfo = $this->attributeSearch->getESFieldInfo($field);
        } catch (\InvalidArgumentException $e) {
            throw new BadRequestHttpException(sprintf('Invalid geo field "%s"', $field), $e);
        }
        if ($fieldInfo->builtIn || GeoPointAttributeType::getName() !== $fieldInfo->type::getName()) {
            throw new BadRequestHttpException(sprintf('Field "%s" is not a geo point attribute', $field));
        }

        [$query] = $this->buildQuery($userId, $groupIds, $options);
        $query->setSize(0);

        $geoFilter = new Query\BoolQuery();
        $geoFilter->addFilter(new Query\Exists($fieldInfo->name));
        if (null !== $workspaceRestriction = $this->attributeSearch->createVisibilityQuery($userId, $groupIds, $field)) {
            $geoFilter->addFilter($workspaceRestriction);
        }

        $tiles = new Aggregation\GeotileGridAggregation('tiles', $fieldInfo->name);
        $tiles->setPrecision(max(0, min(29, $precision)));
        $tiles->setSize(self::MAX_GEO_CLUSTERS);
        if (null !== $bounds) {
            $tiles->setParam('bounds', [
                'top_left' => ['lat' => $bounds['top'], 'lon' => $bounds['left']],
                'bottom_right' => ['lat' => $bounds['bottom'], 'lon' => $bounds['right']],
            ]);
        }
        $tiles->addAggregation(new Aggregation\GeoCentroid('centroid', $fieldInfo->name));
        $tiles->addAggregation(new Aggregation\GeoBounds('bounds', $fieldInfo->name));
        $sample = new Aggregation\TopHits('sample');
        $sample->setSize(1);
        $sample->setSource(false);
        $tiles->addAggregation($sample);

        $geo = new Aggregation\Filter('geo', $geoFilter);
        $geo->addAggregation(new Aggregation\GeoBounds('bounds', $fieldInfo->name));
        $geo->addAggregation($tiles);
        $query->addAggregation($geo);

        $resultSet = $this->index->search($query);
        $geoAgg = $resultSet->getAggregation('geo');

        $clusters = [];
        foreach ($geoAgg['tiles']['buckets'] as $bucket) {
            $clusters[] = new GeoCluster(
                key: $bucket['key'],
                count: $bucket['doc_count'],
                lat: $bucket['centroid']['location']['lat'],
                lng: $bucket['centroid']['location']['lon'],
                bounds: self::normalizeGeoBounds($bucket['bounds']['bounds']),
                assetId: 1 === $bucket['doc_count'] ? ($bucket['sample']['hits']['hits'][0]['_id'] ?? null) : null,
            );
        }

        return new GeoClusterResult(
            total: $resultSet->getTotalHits(),
            geolocated: $geoAgg['doc_count'],
            bounds: isset($geoAgg['bounds']['bounds']) ? self::normalizeGeoBounds($geoAgg['bounds']['bounds']) : null,
            clusters: $clusters,
        );
    }

    /**
     * The values of a facet whose label matches a text, among all those of the assets matching the search.
     *
     * The same answer is given to an unknown facet and to one the user may not read.
     *
     * @param string[]             $groupIds
     * @param string               $facet    the key of the facet (e.g. "@collection", "title_text_s")
     * @param array<string, mixed> $options
     *
     * @throws BadRequestHttpException the values of the facet, or this text, cannot be searched
     */
    public function facetValues(
        ?string $userId,
        array $groupIds,
        string $facet,
        string $search,
        array $options = [],
    ): FacetValueResult {
        $facetField = $this->facetHandler->getBuiltInFacetField($facet)
            ?? $this->attributeSearch->getFacetField($userId, $groupIds, $facet);
        $search = trim($search);
        if (null === $facetField || !$facetField->hasSearchableValues() || '' === $search || mb_strlen($search) > self::MAX_FACET_SEARCH_LENGTH) {
            throw self::createInvalidFacetSearchException();
        }

        [$query] = $this->buildQuery($userId, $groupIds, $options);
        try {
            $match = $this->facetValueMatcher->match($facetField, $search, $userId, $groupIds, $options);
        } catch (\InvalidArgumentException $e) {
            throw self::createInvalidFacetSearchException($e);
        }
        if (null === $match) {
            return new FacetValueResult();
        }

        $terms = new Aggregation\Terms(FacetHandler::VISIBLE_AGG);
        $terms->setField($match->field);
        $terms->setSize($match->size);
        if (is_array($match->include)) {
            $terms->setIncludeAsExactMatch($match->include);
        } elseif (null !== $match->include) {
            $terms->setInclude($match->include);
        }

        // Values the user cannot read must neither be listed nor counted
        $visibility = null === $facetField->builtIn ? $this->attributeSearch->createVisibilityQuery($userId, $groupIds, $facet) : null;
        $query->addAggregation((new Aggregation\Filter('values', $visibility ?? new Query\MatchAll()))->addAggregation($terms));
        $query->setSize(0);
        $query->setTrackTotalHits(false);

        $result = $this->index->search($query)->getAggregation('values')[FacetHandler::VISIBLE_AGG];
        $buckets = $result['buckets'];
        if (null === $match->labelFilter) {
            return new FacetValueResult(
                $this->facetHandler->normalizeFoundBuckets($facetField, array_slice($buckets, 0, FacetValueMatcher::MAX_VALUES)),
                count($buckets) > FacetValueMatcher::MAX_VALUES,
            );
        }

        $buckets = array_values(array_filter(
            $this->facetHandler->normalizeFoundBuckets($facetField, $buckets),
            static fn (array $bucket): bool => ContainsPattern::matches((string) (is_array($bucket['key']) ? $bucket['key']['label'] : $bucket['key']), $match->labelFilter),
        ));

        return new FacetValueResult(
            array_slice($buckets, 0, FacetValueMatcher::MAX_VALUES),
            // The values left out of the aggregation have not been compared to the text
            count($buckets) > FacetValueMatcher::MAX_VALUES || $result['sum_other_doc_count'] > 0,
        );
    }

    private static function createInvalidFacetSearchException(?\Throwable $previous = null): BadRequestHttpException
    {
        return new BadRequestHttpException(sprintf('The values of this facet cannot be searched: "facet" must be the key of a facet listing values and "search" a text of 1 to %d characters', self::MAX_FACET_SEARCH_LENGTH), $previous);
    }

    /**
     * @param array{top_left: array{lat: float, lon: float}, bottom_right: array{lat: float, lon: float}} $bounds
     *
     * @return array{top: float, left: float, bottom: float, right: float}
     */
    private static function normalizeGeoBounds(array $bounds): array
    {
        return [
            'top' => $bounds['top_left']['lat'],
            'left' => $bounds['top_left']['lon'],
            'bottom' => $bounds['bottom_right']['lat'],
            'right' => $bounds['bottom_right']['lon'],
        ];
    }

    /**
     * The filtered query shared by the asset searches: ACL, conditions and full-text query.
     *
     * @param string[]             $groupIds
     * @param array<string, mixed> $options
     *
     * @return array{Query, int, array<string, mixed>, Query\BoolQuery|null} the query, the maximum page size, the resolved
     *                                                                       options and the criteria of the user (conditions and
     *                                                                       query string, without the access filters), null when none
     */
    private function buildQuery(
        ?string $userId,
        array $groupIds,
        array $options,
    ): array {
        $maxLimit = 50;
        $options['userId'] = $userId;
        $options['groupIds'] = $groupIds;

        if (isset($options['savedSearch'])) {
            $options = $this->applySavedSearch($options);
        }

        $filterQueries = [];

        if (isset($options['parent'])) {
            $options['parents'] = [$options['parent']];
        }

        if (isset($options['story'])) {
            $filterQueries[] = new Query\Term(['stories' => $options['story']]);
        }

        if (isset($options['collection'])) {
            // Exact membership: unlike "parents", this does not span the sub-tree.
            // collectionPaths is path-hierarchy analyzed, its "raw" sub-field holds the full paths.
            $collection = $this->findReadableCollection($options['collection']);
            $filterQueries[] = new Query\Term(['collectionPaths.raw' => $collection->getAbsolutePath()]);
        }

        if (!empty($parentIds = self::toIdList($options['parents'] ?? null))) {
            $paths = $this->resolveCollectionPaths($parentIds);

            $filterQueries[] = new Query\Terms(CollectionBuiltInAttribute::getName(), $paths);
        }

        if (isset($options['directCollections'])) {
            $filterQueries[] = new Query\Terms(
                DirectCollectionBuiltInAttribute::getName(),
                $this->resolveCollectionPaths($options['directCollections'])
            );
        }

        if (!empty($assetIds = self::toIdList($options['ids'] ?? null))) {
            $filterQueries[] = new Query\Terms('_id', $assetIds);
            $maxLimit = 500;
        }

        if (!empty($workspaceIds = self::toIdList($options['workspaces'] ?? null))) {
            $filterQueries[] = new Query\Terms('workspaceId', $workspaceIds);
        }

        $hasDeletedFilter = false;
        $hasStatusFilter = false;
        $scoreConditions = [];
        $criteria = new Query\BoolQuery();
        $hasCriteria = false;
        if (null !== $conditions = ($options['conditions'] ?? null)) {
            foreach ($conditions as $condition) {
                if (is_array($condition)) {
                    if ($condition['disabled'] ?? false) {
                        continue;
                    }
                    $query = $condition['query'] ?? '';
                    $condition = ($condition['inversed'] ?? false) ? sprintf('NOT (%s)', $query) : $query;
                }

                // An inverted condition still targets the attribute it negates
                $subject = (string) preg_replace('/^(?:NOT\b\s*|\(\s*)+/', '', (string) $condition);
                if (str_starts_with($subject, DeletedBuiltInAttribute::getKey())) {
                    $hasDeletedFilter = true;
                }
                if (str_starts_with($subject, AssetStatusBuiltInAttribute::getKey())) {
                    $hasStatusFilter = true;
                }
                if ($this->isScoreBasedCondition((string) $condition)) {
                    $scoreConditions[] = (string) $condition;
                } else {
                    $conditionQuery = $this->buildUserConditionQuery($userId, $groupIds, (string) $condition, $options);
                    $filterQueries[] = $conditionQuery;
                    $criteria->addFilter($conditionQuery);
                }
                $hasCriteria = true;
            }
        }

        // e.g. knn must run in a scoring context so results are ranked by similarity, and look for the
        // nearest neighbors among the assets matching the other filters
        $mustQueries = array_map(
            fn (string $condition): Query\AbstractQuery => $this->buildUserConditionQuery($userId, $groupIds, $condition, $options, $filterQueries),
            $scoreConditions,
        );
        foreach ($mustQueries as $mustQuery) {
            $criteria->addMust($mustQuery);
        }

        $filterQueries = array_merge($this->createBaseFilterQueries(
            $userId,
            $groupIds,
            $options,
            filterDeleted: !$hasDeletedFilter,
            filterStatus: !$hasStatusFilter && !$hasDeletedFilter,
        ), $filterQueries);

        $filterQuery = new Query\BoolQuery();
        foreach ($filterQueries as $query) {
            $filterQuery->addFilter($query);
        }
        foreach ($mustQueries as $query) {
            $filterQuery->addMust($query);
        }

        $queryString = trim($options['query'] ?? '');
        $parsed = $this->queryStringParser->parseQuery($queryString);

        if (!empty($parsed['should'])) {
            $multiMatch = $this->attributeSearch->buildAttributeQuery(
                $this->attributeSearch->buildSearchableAttributeDefinitionsGroups($userId, $groupIds), $parsed['should'], $options);
            if (Uuid::isValid($parsed['should'])) {
                // A bare UUID also finds the asset having this ID or using this file
                $id = strtolower($parsed['should']);
                $uuidQuery = new Query\BoolQuery()
                    ->addShould(new Query\Ids([$id]))
                    ->addShould(new Query\Terms(FileIdBuiltInAttribute::getName(), [$id]))
                    ->setMinimumShouldMatch(1);
                if (null !== $multiMatch) {
                    $uuidQuery->addShould($multiMatch);
                }
                $multiMatch = $uuidQuery;
            }
            $filterQuery->addMust($multiMatch);
            $criteria->addMust($multiMatch);
            $hasCriteria = true;
        }
        foreach ($parsed['must'] as $must) {
            $multiMatch = $this->attributeSearch->buildAttributeQuery(
                $this->attributeSearch->buildSearchableAttributeDefinitionsGroups($userId, $groupIds), $must, array_merge($options, [
                    AttributeSearch::OPT_STRICT_PHRASE => true,
                ]));
            $filterQuery->addMust($multiMatch);
            $criteria->addMust($multiMatch);
            $hasCriteria = true;
        }

        $query = new Query();
        $query->setTrackTotalHits();
        $query->setQuery($filterQuery);

        return [$query, $maxLimit, $options, $hasCriteria ? $criteria : null];
    }

    /**
     * @param string[]              $groupIds
     * @param array<string, mixed>  $options
     * @param Query\AbstractQuery[] $knnFilters see SimilarAssetSearch::OPT_SEARCH_FILTERS
     */
    private function buildUserConditionQuery(?string $userId, array $groupIds, string $condition, array $options, array $knnFilters = []): Query\AbstractQuery
    {
        return $this->attributeSearch->buildConditionQuery(
            $this->attributeSearch->buildSearchableAttributeDefinitionsGroups($userId, $groupIds),
            $condition,
            [
                ...$options,
                AQLToESQuery::OPT_TRUSTED_CONDITIONS => false,
                SimilarAssetSearch::OPT_SEARCH_FILTERS => $knnFilters,
            ]
        );
    }

    /**
     * Filters shared by every search on the asset index: ACL, attribute filter rules and, unless the
     * caller filters on them itself, "not deleted" and "accepted" status.
     * When the caller does filter on them, the deleted and quarantined assets stay restricted
     * to the users the AssetVoter lets read them: the caller's conditions cannot widen that.
     *
     * @param string[]             $groupIds
     * @param array<string, mixed> $options
     *
     * @return Query\AbstractQuery[]
     *
     * @throws NoWorkspaceAllowedException
     */
    public function createBaseFilterQueries(
        ?string $userId,
        array $groupIds,
        array $options = [],
        bool $filterDeleted = true,
        bool $filterStatus = true,
    ): array {
        $options['userId'] = $userId;
        $options['groupIds'] = $groupIds;

        $filterQueries = [];
        if (null !== $aclBoolQuery = $this->createACLBoolQuery($userId, $groupIds, WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE)) {
            $filterQueries[] = $aclBoolQuery;
        }

        if (null !== $attrFilterQuery = $this->buildAttributeFilterQuery($userId, $groupIds, $options)) {
            $filterQueries[] = $attrFilterQuery;
        }
        $filterQueries[] = $this->deletedBuiltInAttribute->createFilterQuery($filterDeleted ? false : null, ConditionOperatorEnum::EQUALS, $options);
        $filterQueries[] = $filterStatus
            ? $this->assetStatusBuiltInAttribute->createFilterQuery(AssetStatusEnum::Accepted, ConditionOperatorEnum::EQUALS, $options)
            : $this->assetStatusBuiltInAttribute->createVisibleFilterQuery($options);

        return $filterQueries;
    }

    /**
     * A collection filtering the search must be readable: it would otherwise reveal which of the
     * readable assets belong to it. It is then answered like an unknown collection.
     */
    private function findReadableCollection(mixed $id): Collection
    {
        $collection = is_string($id) && Uuid::isValid($id) ? $this->collectionRepository->find($id) : null;
        if (null === $collection || !$this->isGranted(AbstractVoter::READ, $collection)) {
            throw new NotFoundHttpException(sprintf('%s %s not found', Collection::class, is_scalar($id) ? $id : get_debug_type($id)));
        }

        return $collection;
    }

    /**
     * @param string|string[] $collectionIds
     *
     * @return string[] the absolute path of each requested collection the user can read
     */
    private function resolveCollectionPaths(array|string $collectionIds): array
    {
        $collections = array_filter(
            $this->collectionRepository->findByIdsWithAncestors(self::toIdList($collectionIds)),
            fn (Collection $collection): bool => $this->isGranted(AbstractVoter::READ, $collection),
        );
        $paths = array_values(array_map(fn (Collection $collection): string => $collection->getAbsolutePath(), $collections));

        if (empty($paths)) {
            throw new NotFoundHttpException('Collections not found');
        }

        return $paths;
    }

    /**
     * @param string[]             $groupIds
     * @param array<string, mixed> $options
     */
    private function buildAttributeFilterQuery(?string $userId, array $groupIds, array $options): ?Query\BoolQuery
    {
        return $this->buildRuleSetQuery($this->attributeFilterManager->getUserRules($userId, $groupIds), $options);
    }

    /**
     * @param array<string, string[]> $ruleSet AQL conditions indexed by workspace ID
     * @param array<string, mixed>    $options
     */
    private function buildRuleSetQuery(array $ruleSet, array $options): ?Query\BoolQuery
    {
        if (empty($ruleSet)) {
            return null;
        }

        $attributeGroups = $this->attributeSearch->buildAllAttributeDefinitionsGroups();
        $query = new Query\BoolQuery();
        $hasConditions = false;

        foreach ($ruleSet as $wId => $conditions) {
            foreach ($conditions as $condition) {
                try {
                    $conditionQuery = $this->attributeSearch->buildRuleConditionQuery(
                        $attributeGroups,
                        $condition,
                        $options,
                    );
                } catch (UnsupportedEvaluationException $e) {
                    $this->logger->warning('Attribute filter rule condition not evaluable', [
                        'workspaceId' => $wId,
                        'condition' => $condition,
                        'error' => $e->getMessage(),
                    ]);
                    $conditionQuery = new Query\MatchNone();
                } catch (\Throwable $e) {
                    // Fail-closed: hide the whole workspace rather than breaking search or leaking assets
                    $this->logger->error('Invalid attribute filter rule condition', [
                        'workspaceId' => $wId,
                        'condition' => $condition,
                        'error' => $e->getMessage(),
                    ]);
                    $conditionQuery = new Query\MatchNone();
                }

                $scoped = new Query\BoolQuery();
                $notWorkspace = new Query\BoolQuery();
                $notWorkspace->addMustNot(new Query\Term(['workspaceId' => $wId]));
                $scoped->addShould($notWorkspace);
                $scoped->addShould($conditionQuery);

                $query->addMust($scoped);
                $hasConditions = true;
            }
        }

        if (!$hasConditions) {
            return null;
        }

        return $query;
    }

    /**
     * Applies a saved search as the base of the search: the request refines it but cannot widen it.
     * Only the query, conditions and sort of its data are used.
     *
     * @param array<string, mixed> $options
     *
     * @return array<string, mixed>
     */
    private function applySavedSearch(array $options): array
    {
        /** @var SavedSearch $savedSearch */
        $savedSearch = DoctrineUtil::findStrictByRepo($this->savedSearchRepository, $options['savedSearch'], throw404: true);
        $this->denyAccessUnlessGranted(AbstractVoter::READ, $savedSearch);

        $data = $savedSearch->getData();

        if ('' === trim($options['query'] ?? '') && is_string($data['query'] ?? null)) {
            $options['query'] = $data['query'];
        }

        $conditions = array_merge(
            array_values((array) ($data['conditions'] ?? [])),
            array_values((array) ($options['conditions'] ?? [])),
        );
        if (!empty($conditions)) {
            $options['conditions'] = $conditions;
        }

        if (!isset($options['order']) && is_array($data['sortBy'] ?? null)) {
            $order = [];
            $group = null;
            foreach ($data['sortBy'] as $sortBy) {
                if (!is_array($sortBy) || !is_string($sortBy['a'] ?? null)) {
                    continue;
                }
                $order[$sortBy['a']] = 1 === ($sortBy['w'] ?? 0) ? 'desc' : 'asc';
                if (null === $group && ($sortBy['g'] ?? false)) {
                    $group = $sortBy['a'];
                }
            }

            if (!empty($order)) {
                $options['order'] = $order;
                $options[self::OPT_SAVED_SORT] = true;
                if (null !== $group && !isset($options['group']) && $this->isGroupableField($group, $options)) {
                    $options['group'] = [$group];
                }
            }
        }

        return $options;
    }

    /**
     * Grouping exposes the value of the first asset of each group: only a built-in attribute enabled
     * for the user or an attribute the user may read can group the results.
     *
     * @param array<string, mixed> $options
     */
    private function isGroupableField(string $field, array $options): bool
    {
        try {
            $esFieldInfo = $this->attributeSearch->getESFieldInfo($field);
        } catch (\InvalidArgumentException) {
            return false;
        }

        if (!$esFieldInfo->enabled) {
            return false;
        }

        return $esFieldInfo->builtIn
            || $this->attributeSearch->isReadableAttributeKey($options['userId'] ?? null, $options['groupIds'] ?? [], $field);
    }

    /**
     * @param array<string, mixed> $options
     * @param bool                 $scoring whether the query ranks the assets: the default order starts with the score
     */
    private function applySort(Query $query, array $options, bool $scoring): void
    {
        // A saved search must stay usable once a field it sorts on is gone: its invalid fields are skipped
        $lenient = $options[self::OPT_SAVED_SORT] ?? false;
        $sort = [];
        if (isset($options['order'])) {
            if (!is_array($options['order'])) {
                throw new BadRequestHttpException('Invalid sort: expected order[<field>]=asc|desc');
            }
            foreach ($options['order'] as $field => $way) {
                if (!is_string($field)) {
                    if ($lenient) {
                        continue;
                    }
                    throw new BadRequestHttpException(sprintf('Invalid sort field "%s"', $field));
                }
                $w = strtoupper((string) $way);
                if (!in_array($w, ['ASC', 'DESC'], true)) {
                    if ($lenient) {
                        continue;
                    }
                    throw new BadRequestHttpException(sprintf('Invalid sort way "%s"', $way));
                }

                $builtInAttribute = $this->builtInAttributeRegistry->getBuiltInAttribute($field);
                if (null !== $builtInAttribute && !$builtInAttribute->isSortable()) {
                    if ($lenient) {
                        continue;
                    }
                    throw new BadRequestHttpException(sprintf('Attribute "%s" is not sortable', $field));
                }
                if ($builtInAttribute instanceof CustomSortBuiltInAttributeInterface) {
                    try {
                        $sort[] = $builtInAttribute->createSortClause($w, $options);
                    } catch (BadRequestHttpException $e) {
                        if (!$lenient) {
                            throw $e;
                        }
                    }

                    continue;
                }

                try {
                    $esFieldInfo = $this->attributeSearch->getESFieldInfo($field);
                } catch (\InvalidArgumentException $e) {
                    if ($lenient) {
                        continue;
                    }
                    throw new BadRequestHttpException(sprintf('Invalid sort attribute "%s". Did you forget prefixing with "@" for built-in or use "field_type_s" format', $field), $e);
                }
                if (!$esFieldInfo->enabled) {
                    continue;
                }
                // Sorting on values the user cannot read would reveal their order
                if (!$esFieldInfo->builtIn && !$this->attributeSearch->isReadableAttributeKey($options['userId'] ?? null, $options['groupIds'] ?? [], $field)) {
                    if ($lenient) {
                        continue;
                    }
                    throw new BadRequestHttpException(sprintf('Cannot sort on attribute "%s": it does not exist or you are not allowed to read it', $field));
                }
                if (!$esFieldInfo->builtIn && false === $this->attributeSearch->isSortableAttributeKey($field)) {
                    if ($lenient) {
                        continue;
                    }
                    throw new BadRequestHttpException(sprintf('Attribute "%s" is not sortable', $field));
                }

                $fieldName = $esFieldInfo->name;
                if ($esFieldInfo->type->getElasticSearchSortSubField()) {
                    $fieldName .= '.'.$esFieldInfo->type->getElasticSearchSortSubField();
                }

                if ($esFieldInfo->builtIn) {
                    $sort[] = [$fieldName => $w];

                    continue;
                }

                $readableWorkspaceIds = $this->attributeSearch->getReadableWorkspaceIds($options['userId'] ?? null, $options['groupIds'] ?? [], $field);
                $hiddenScopes = $this->attributeSearch->getHiddenScopes($options['userId'] ?? null, $options['groupIds'] ?? [], $field);
                if (null === $readableWorkspaceIds && empty($hiddenScopes)) {
                    $sort[] = [$fieldName => [
                        'order' => $w,
                        'unmapped_type' => 'keyword',
                    ]];

                    continue;
                }

                // The values the user cannot read (other workspaces, assets where asset policies hide the attribute) must not order the assets
                if (null === $restrictedSort = self::createRestrictedSort($fieldName, $esFieldInfo->type, $w, $readableWorkspaceIds, $hiddenScopes)) {
                    if ($lenient) {
                        continue;
                    }
                    throw new BadRequestHttpException(sprintf('Cannot sort on attribute "%s": you are not allowed to read it in every workspace', $field));
                }
                $sort[] = $restrictedSort;
            }
        }

        if (!isset($options['order']) || ($lenient && empty($sort))) {
            // Every asset has the same score without one: sorting on it would keep Elasticsearch from
            // skipping the documents that cannot reach the page.
            $sort[] = $scoring ? [
                '_score' => 'DESC',
                'createdAt' => 'DESC',
            ] : [
                'createdAt' => 'DESC',
            ];
        }

        $sort[] = ['microseconds' => 'DESC'];
        $sort[] = ['sequence' => 'ASC'];

        $query->setSort($sort);
    }

    /**
     * @param string[]|null                       $workspaceIds null for every workspace
     * @param list<array{w: string, p: string[]}> $hiddenScopes
     *
     * @return array<string, mixed>|null
     */
    private static function createRestrictedSort(string $fieldName, AttributeTypeInterface $type, string $way, ?array $workspaceIds, array $hiddenScopes): ?array
    {
        $kind = null !== $type->getElasticSearchSortSubField() ? 's' : match ($type->getElasticSearchType()) {
            'keyword', 'ip' => 's',
            'long', 'integer', 'short', 'byte', 'double', 'float', 'half_float', 'scaled_float', 'unsigned_long' => 'n',
            'date' => 'd',
            'boolean' => 'b',
            default => null,
        };
        if (null === $kind) {
            return null;
        }

        $asc = 'ASC' === $way;
        if ('s' === $kind) {
            // Code point U+10FFFF sorts after any value, the empty string before
            $missing = $asc ? "\u{10FFFF}" : '';
        } else {
            $missing = $asc ? PHP_FLOAT_MAX : -PHP_FLOAT_MAX;
        }

        return [
            '_script' => [
                'type' => 's' === $kind ? 'string' : 'number',
                'order' => $way,
                'script' => [
                    'lang' => 'painless',
                    'source' => 's' === $kind ? self::RESTRICTED_SORT_STRING_SCRIPT : self::RESTRICTED_SORT_NUMBER_SCRIPT,
                    'params' => [
                        'f' => $fieldName,
                        'w' => null !== $workspaceIds ? array_values($workspaceIds) : null,
                        'x' => $hiddenScopes,
                        'asc' => $asc,
                        'k' => $kind,
                        'm' => $missing,
                    ],
                ],
            ],
        ];
    }

    protected function createListedSubject(): Asset
    {
        return new Asset();
    }
}
