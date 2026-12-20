<?php

declare(strict_types=1);

namespace App\Elasticsearch;

use App\Attribute\AttributeInterface;
use App\Entity\Core\Attribute;
use App\Service\Asset\AssetPolicy\AssetPolicyManager;
use Elastica\Aggregation;
use Elastica\Index;
use Elastica\Query;
use Elastica\Result;
use Elastica\ResultSet;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The attribute values of some definitions across the assets the user can read, from the
 * "attributeValues" nested field of the asset documents (see AssetPostTransformListener).
 *
 * The assets are paginated (newest first) and filtered like any asset search
 * (AssetSearch::createBaseFilterQueries()); the values of a definition that an asset policy
 * hides from the user on an asset do not count (see HiddenAttributeScope).
 */
class AttributeValueSearch extends AbstractSearch
{
    /**
     * Matching values returned per asset (bounded by the index.max_inner_result_window setting).
     */
    final public const int MAX_VALUES_PER_ASSET = 100;

    private const string INNER_HITS_NAME = 'values';

    /**
     * Values per query, well below the max_terms_count of the index (65536).
     */
    private const int TERMS_CHUNK_SIZE = 10000;

    public function __construct(
        #[Autowire(service: 'fos_elastica.index.asset')]
        private readonly Index $index,
        private readonly AssetSearch $assetSearch,
        private readonly AssetPolicyManager $assetPolicyManager,
    ) {
    }

    /**
     * The asset IDs of the page in order, the matching attribute IDs of each of them, and the
     * number of matching assets. An asset matches when it holds a matching value the user may
     * see; its attribute IDs are those of every matching value, hidden by an asset policy or not.
     *
     * @param string[] $groupIds
     * @param string[] $definitionIds
     * @param string[] $values        exact values, any when empty
     *
     * @return array{assetIds: string[], attributeIds: array<string, string[]>, total: int}
     */
    public function search(
        ?string $userId,
        array $groupIds,
        array $definitionIds,
        array $values = [],
        ?int $origin = null,
        ?string $assetId = null,
        int $page = 1,
        int $limit = 30,
    ): array {
        $empty = ['assetIds' => [], 'attributeIds' => [], 'total' => 0];
        if (empty($definitionIds)) {
            return $empty;
        }

        try {
            $baseFilters = $this->assetSearch->createBaseFilterQueries($userId, $groupIds);
        } catch (NoWorkspaceAllowedException) {
            return $empty;
        }

        $innerHits = new Query\InnerHits();
        $innerHits->setName(self::INNER_HITS_NAME);
        $innerHits->setSize(self::MAX_VALUES_PER_ASSET);
        $innerHits->setSource(false);
        $innerHits->setParam('docvalue_fields', [AttributeInterface::VALUES_FIELD.'.attributeId']);

        $nestedQuery = $this->createNestedQuery(self::createValueQuery($definitionIds, $values, $origin));
        $nestedQuery->setInnerHits($innerHits);

        $filterQuery = new Query\BoolQuery();
        foreach ($baseFilters as $filter) {
            $filterQuery->addFilter($filter);
        }
        if (null !== $assetId) {
            $filterQuery->addFilter(new Query\Terms('_id', [$assetId]));
        }

        $groups = HiddenAttributeScope::groupDefinitions($definitionIds, $this->assetPolicyManager->getHiddenAttributeScopes($userId, $groupIds));
        if (1 === count($groups) && empty($groups[0]['scopes'])) {
            $filterQuery->addFilter($nestedQuery);
        } else {
            $visibleValueQuery = new Query\BoolQuery();
            $visibleValueQuery->setMinimumShouldMatch(1);
            foreach ($groups as $group) {
                $groupQuery = HiddenAttributeScope::createExclusionQuery($group['scopes']) ?? new Query\BoolQuery();
                $groupQuery->addFilter($this->createNestedQuery(self::createValueQuery($group['definitionIds'], $values, $origin)));
                $visibleValueQuery->addShould($groupQuery);
            }
            $filterQuery->addFilter($visibleValueQuery);
            // Does not restrict the assets (the bool query has filters): only collects their matching values
            $filterQuery->addShould($nestedQuery);
        }

        $query = new Query($filterQuery);
        $query->setSource(false);
        $query->setTrackTotalHits();
        // Same tiebreakers as the default asset search order: sorting on _id is disabled since Elasticsearch 8
        $query->setSort([
            ['createdAt' => 'DESC'],
            ['microseconds' => 'DESC'],
            ['sequence' => 'ASC'],
        ]);
        $query->setFrom((max(1, $page) - 1) * $limit);
        $query->setSize($limit);

        /** @var ResultSet $resultSet */
        $resultSet = $this->executeSearch(fn (): ResultSet => $this->index->search($query));

        $assetIds = [];
        $attributeIds = [];
        foreach ($resultSet->getResults() as $result) {
            $id = (string) $result->getId();
            $assetIds[] = $id;
            $attributeIds[$id] = self::getInnerAttributeIds($result);
        }

        return [
            'assetIds' => $assetIds,
            'attributeIds' => $attributeIds,
            'total' => $resultSet->getTotalHits(),
        ];
    }

    /**
     * How many attribute values of the definitions hold each of the values (an entity ID), and
     * how many of them were set by a user, across the assets the user may see (quarantined ones
     * included when the user has access to them), leaving out the values of a definition that an
     * asset policy hides from the user on their asset.
     *
     * @param string[] $groupIds
     * @param string[] $definitionIds
     * @param string[] $values
     *
     * @return array<string, array{attributes: int, humanAttributes: int}>
     */
    public function countUsage(?string $userId, array $groupIds, array $definitionIds, array $values): array
    {
        $values = array_values(array_unique($values));
        $search = $this->searchUsage($userId, $groupIds, $definitionIds, $values, byValue: true);
        if (null === $search) {
            return [];
        }
        [$resultSet, $groupCount] = $search;

        $usage = [];
        for ($i = 0; $i < $groupCount; ++$i) {
            foreach ($resultSet->getAggregation('group_'.$i)['usage']['matching']['values']['buckets'] ?? [] as $bucket) {
                $key = (string) $bucket['key'];
                $usage[$key] ??= ['attributes' => 0, 'humanAttributes' => 0];
                $usage[$key]['attributes'] += (int) $bucket['doc_count'];
                $usage[$key]['humanAttributes'] += (int) ($bucket['human']['doc_count'] ?? 0);
            }
        }

        return $usage;
    }

    /**
     * The sum of countUsage() over the values, whatever their number: they are queried by chunks, below the
     * max_terms_count of the index, and only the totals are aggregated.
     *
     * @param string[] $groupIds
     * @param string[] $definitionIds
     * @param string[] $values
     *
     * @return array{attributes: int, humanAttributes: int}
     */
    public function countTotalUsage(?string $userId, array $groupIds, array $definitionIds, array $values): array
    {
        $total = ['attributes' => 0, 'humanAttributes' => 0];
        foreach (array_chunk(array_values(array_unique($values)), self::TERMS_CHUNK_SIZE) as $chunk) {
            $search = $this->searchUsage($userId, $groupIds, $definitionIds, $chunk, byValue: false);
            if (null === $search) {
                return $total;
            }
            [$resultSet, $groupCount] = $search;
            // An attribute value holds a single entity: the chunks count disjoint values
            for ($i = 0; $i < $groupCount; ++$i) {
                $matching = $resultSet->getAggregation('group_'.$i)['usage']['matching'] ?? [];
                $total['attributes'] += (int) ($matching['doc_count'] ?? 0);
                $total['humanAttributes'] += (int) ($matching['human']['doc_count'] ?? 0);
            }
        }

        return $total;
    }

    /**
     * @param string[] $groupIds
     * @param string[] $definitionIds
     * @param string[] $values
     * @param bool     $byValue       the counts per value, or only the totals
     *
     * @return array{0: ResultSet, 1: int}|null the result and the number of aggregated groups
     */
    private function searchUsage(?string $userId, array $groupIds, array $definitionIds, array $values, bool $byValue): ?array
    {
        if (empty($definitionIds) || empty($values)) {
            return null;
        }

        try {
            $baseFilters = $this->assetSearch->createBaseFilterQueries($userId, $groupIds, filterStatus: false);
        } catch (NoWorkspaceAllowedException) {
            return null;
        }

        $filterQuery = new Query\BoolQuery();
        foreach ($baseFilters as $filter) {
            $filterQuery->addFilter($filter);
        }
        $filterQuery->addFilter($this->createNestedQuery(self::createValueQuery($definitionIds, $values)));

        $query = new Query($filterQuery);
        $query->setSize(0);
        $query->setTrackTotalHits(false);

        // One aggregation per group of definitions hidden on the same assets: a nested aggregation
        // cannot filter on the asset, the filter wraps it.
        $groups = HiddenAttributeScope::groupDefinitions($definitionIds, $this->assetPolicyManager->getHiddenAttributeScopes($userId, $groupIds));
        foreach ($groups as $i => $group) {
            $valueQuery = self::createValueQuery($group['definitionIds'], $values);
            $human = new Aggregation\Filter('human', new Query\Term([AttributeInterface::VALUES_FIELD.'.origin' => Attribute::ORIGIN_HUMAN]));
            // The other values of the matching assets are left out
            $matching = new Aggregation\Filter('matching', $valueQuery);
            if ($byValue) {
                $byValueAgg = new Aggregation\Terms('values');
                $byValueAgg->setField(AttributeInterface::VALUES_FIELD.'.value');
                $byValueAgg->setSize(count($values));
                $byValueAgg->addAggregation($human);
                $matching->addAggregation($byValueAgg);
            } else {
                $matching->addAggregation($human);
            }
            $nested = new Aggregation\Nested('usage', AttributeInterface::VALUES_FIELD);
            $nested->addAggregation($matching);

            $visible = new Aggregation\Filter('group_'.$i, HiddenAttributeScope::createExclusionQuery($group['scopes']) ?? new Query\MatchAll());
            $visible->addAggregation($nested);
            $query->addAggregation($visible);
        }

        /** @var ResultSet $resultSet */
        $resultSet = $this->executeSearch(fn (): ResultSet => $this->index->search($query));

        return [$resultSet, count($groups)];
    }

    /**
     * Per value (an entity ID) of the definitions, across the assets the user may see (quarantined ones
     * included when the user has access to them), leaving out the values of a definition that an asset
     * policy hides from the user on their asset: the attribute values holding it, the validated ones
     * (Attribute::isValidated()), the machine values accepted by a user, and the declined suggestions.
     *
     * @param string[] $groupIds
     * @param string[] $definitionIds
     * @param string[] $values
     *
     * @return array<string, array{values: int, validated: int, accepted: int, declined: int}> the values found only
     */
    public function countAudit(?string $userId, array $groupIds, array $definitionIds, array $values): array
    {
        $values = array_values(array_unique($values));
        if (empty($definitionIds) || empty($values)) {
            return [];
        }

        try {
            $baseFilters = $this->assetSearch->createBaseFilterQueries($userId, $groupIds, filterStatus: false);
        } catch (NoWorkspaceAllowedException) {
            return [];
        }

        $filterQuery = new Query\BoolQuery();
        foreach ($baseFilters as $filter) {
            $filterQuery->addFilter($filter);
        }
        $holding = new Query\BoolQuery();
        $holding->setMinimumShouldMatch(1);
        $holding->addShould($this->createNestedQuery(self::createValueQuery($definitionIds, $values)));
        $holding->addShould($this->createNestedQuery(
            self::createValueQuery($definitionIds, $values, field: AttributeInterface::DECLINED_VALUES_FIELD),
            AttributeInterface::DECLINED_VALUES_FIELD,
        ));
        $filterQuery->addFilter($holding);

        $query = new Query($filterQuery);
        $query->setSize(0);
        $query->setTrackTotalHits(false);

        $groups = HiddenAttributeScope::groupDefinitions($definitionIds, $this->assetPolicyManager->getHiddenAttributeScopes($userId, $groupIds));
        foreach ($groups as $i => $group) {
            $byValue = self::createTermsAggregation(AttributeInterface::VALUES_FIELD, count($values));
            $byValue->addAggregation(new Aggregation\Filter('validated', self::createValidatedQuery()));
            $accepted = self::createValidatedQuery();
            $accepted->addFilter(new Query\Term([AttributeInterface::VALUES_FIELD.'.origin' => Attribute::ORIGIN_MACHINE]));
            $byValue->addAggregation(new Aggregation\Filter('accepted', $accepted));
            $matching = new Aggregation\Filter('matching', self::createValueQuery($group['definitionIds'], $values));
            $matching->addAggregation($byValue);
            $nested = new Aggregation\Nested('usage', AttributeInterface::VALUES_FIELD);
            $nested->addAggregation($matching);

            $declinedMatching = new Aggregation\Filter('matching', self::createValueQuery($group['definitionIds'], $values, field: AttributeInterface::DECLINED_VALUES_FIELD));
            $declinedMatching->addAggregation(self::createTermsAggregation(AttributeInterface::DECLINED_VALUES_FIELD, count($values)));
            $declined = new Aggregation\Nested('declined', AttributeInterface::DECLINED_VALUES_FIELD);
            $declined->addAggregation($declinedMatching);

            $visible = new Aggregation\Filter('group_'.$i, HiddenAttributeScope::createExclusionQuery($group['scopes']) ?? new Query\MatchAll());
            $visible->addAggregation($nested);
            $visible->addAggregation($declined);
            $query->addAggregation($visible);
        }

        /** @var ResultSet $resultSet */
        $resultSet = $this->executeSearch(fn (): ResultSet => $this->index->search($query));

        $counts = [];
        $empty = ['values' => 0, 'validated' => 0, 'accepted' => 0, 'declined' => 0];
        foreach (array_keys($groups) as $i) {
            $group = $resultSet->getAggregation('group_'.$i);
            foreach ($group['usage']['matching']['values']['buckets'] ?? [] as $bucket) {
                $key = (string) $bucket['key'];
                $counts[$key] ??= $empty;
                $counts[$key]['values'] += (int) $bucket['doc_count'];
                $counts[$key]['validated'] += (int) ($bucket['validated']['doc_count'] ?? 0);
                $counts[$key]['accepted'] += (int) ($bucket['accepted']['doc_count'] ?? 0);
            }
            foreach ($group['declined']['matching']['values']['buckets'] ?? [] as $bucket) {
                $key = (string) $bucket['key'];
                $counts[$key] ??= $empty;
                $counts[$key]['declined'] += (int) $bucket['doc_count'];
            }
        }

        return $counts;
    }

    /**
     * Per value (an entity ID) of the definitions, up to $size assets holding it as a validated value
     * (Attribute::isValidated()) and having an image embedding, newest first, among the assets the user
     * may see, leaving out the values that an asset policy hides from the user on their asset.
     *
     * @param string[] $groupIds
     * @param string[] $definitionIds
     * @param string[] $values
     *
     * @return array<string, list<string>> the asset IDs by value
     */
    public function sampleValidatedAssets(?string $userId, array $groupIds, array $definitionIds, array $values, int $size): array
    {
        $values = array_values(array_unique($values));
        if (empty($definitionIds) || empty($values) || $size < 1) {
            return [];
        }

        try {
            $baseFilters = $this->assetSearch->createBaseFilterQueries($userId, $groupIds, filterStatus: false);
        } catch (NoWorkspaceAllowedException) {
            return [];
        }

        $validatedValueQuery = static function (array $definitionIds) use ($values): Query\BoolQuery {
            $valueQuery = self::createValueQuery($definitionIds, $values);
            $valueQuery->addFilter(new Query\Term([AttributeInterface::VALUES_FIELD.'.validated' => true]));

            return $valueQuery;
        };

        $filterQuery = new Query\BoolQuery();
        foreach ($baseFilters as $filter) {
            $filterQuery->addFilter($filter);
        }
        $filterQuery->addFilter(new Query\Exists('embeddingModel'));
        $filterQuery->addFilter($this->createNestedQuery($validatedValueQuery($definitionIds)));

        $query = new Query($filterQuery);
        $query->setSize(0);
        $query->setTrackTotalHits(false);

        $groups = HiddenAttributeScope::groupDefinitions($definitionIds, $this->assetPolicyManager->getHiddenAttributeScopes($userId, $groupIds));
        foreach ($groups as $i => $group) {
            $sample = new Aggregation\TopHits('sample');
            $sample->setSize($size);
            $sample->setSource(false);
            $sample->setSort([['createdAt' => 'DESC']]);
            // Back to the asset documents, out of the nested values
            $assets = new Aggregation\ReverseNested('assets');
            $assets->addAggregation($sample);
            $byValue = self::createTermsAggregation(AttributeInterface::VALUES_FIELD, count($values));
            $byValue->addAggregation($assets);
            $matching = new Aggregation\Filter('matching', $validatedValueQuery($group['definitionIds']));
            $matching->addAggregation($byValue);
            $nested = new Aggregation\Nested('usage', AttributeInterface::VALUES_FIELD);
            $nested->addAggregation($matching);

            $visible = new Aggregation\Filter('group_'.$i, HiddenAttributeScope::createExclusionQuery($group['scopes']) ?? new Query\MatchAll());
            $visible->addAggregation($nested);
            $query->addAggregation($visible);
        }

        /** @var ResultSet $resultSet */
        $resultSet = $this->executeSearch(fn (): ResultSet => $this->index->search($query));

        $samples = [];
        foreach (array_keys($groups) as $i) {
            foreach ($resultSet->getAggregation('group_'.$i)['usage']['matching']['values']['buckets'] ?? [] as $bucket) {
                $key = (string) $bucket['key'];
                foreach ($bucket['assets']['sample']['hits']['hits'] ?? [] as $hit) {
                    $samples[$key][(string) $hit['_id']] = true;
                }
            }
        }

        return array_map(static fn (array $ids): array => array_slice(array_map('strval', array_keys($ids)), 0, $size), $samples);
    }

    private static function createTermsAggregation(string $field, int $size): Aggregation\Terms
    {
        $aggregation = new Aggregation\Terms('values');
        $aggregation->setField($field.'.value');
        $aggregation->setSize(max(1, $size));

        return $aggregation;
    }

    private static function createValidatedQuery(): Query\BoolQuery
    {
        $query = new Query\BoolQuery();
        $query->addFilter(new Query\Term([AttributeInterface::VALUES_FIELD.'.validated' => true]));

        return $query;
    }

    /**
     * @param string[] $definitionIds
     * @param string[] $values        exact values, any when empty
     */
    private static function createValueQuery(array $definitionIds, array $values = [], ?int $origin = null, string $field = AttributeInterface::VALUES_FIELD): Query\BoolQuery
    {
        $valueQuery = new Query\BoolQuery();
        $valueQuery->addFilter(new Query\Terms($field.'.definitionId', array_values($definitionIds)));
        if (!empty($values)) {
            $valueQuery->addFilter(new Query\Terms($field.'.value', array_values($values)));
        }
        if (null !== $origin) {
            $valueQuery->addFilter(new Query\Term([$field.'.origin' => $origin]));
        }

        return $valueQuery;
    }

    private function createNestedQuery(Query\AbstractQuery $valueQuery, string $path = AttributeInterface::VALUES_FIELD): Query\Nested
    {
        $nestedQuery = new Query\Nested();
        $nestedQuery->setPath($path);
        $nestedQuery->setQuery($valueQuery);

        return $nestedQuery;
    }

    /**
     * @return string[]
     */
    private static function getInnerAttributeIds(Result $result): array
    {
        $ids = [];
        foreach ($result->getHit()['inner_hits'][self::INNER_HITS_NAME]['hits']['hits'] ?? [] as $innerHit) {
            foreach ($innerHit['fields'][AttributeInterface::VALUES_FIELD.'.attributeId'] ?? [] as $id) {
                $ids[] = (string) $id;
            }
        }

        return $ids;
    }
}
