<?php

declare(strict_types=1);

namespace App\Elasticsearch;

use App\Elasticsearch\Query\Knn;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetEmbedding;
use App\Service\Vector\AssetEmbeddingManager;
use Elastica\Index;
use Elastica\Query;
use FOS\ElasticaBundle\Finder\TransformedFinder;
use FOS\ElasticaBundle\HybridResult;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

class SimilarAssetSearch
{
    /**
     * The other filters of the search (Query\AbstractQuery[]): the nearest neighbors are looked for
     * among the assets they match, rather than filtered afterwards.
     */
    final public const string OPT_SEARCH_FILTERS = 'knnSearchFilters';

    public function __construct(
        #[Autowire(service: 'fos_elastica.finder.asset')]
        private readonly TransformedFinder $finder,
        private readonly AssetEmbeddingManager $assetEmbeddingManager,
        private readonly AssetSearch $assetSearch,
        #[Autowire(service: 'fos_elastica.index.asset')]
        private readonly Index $index,
    ) {
    }

    /**
     * The assets of the workspace nearest to an asset, itself excluded, looked for on behalf of
     * the workspace rather than of a user: among the ones every reader of the workspace sees (see
     * AssetSearch::createEveryReaderFilterQueries()) or, with $everyReaderOnly false, among all
     * of them whatever their rights. The trash and the quarantine are left out anyway.
     *
     * @return array<string, float> the cosine similarity by asset ID, the nearest first
     */
    public function findWorkspaceNeighbors(Asset $asset, AssetEmbedding $embedding, int $limit, bool $everyReaderOnly): array
    {
        $workspace = $asset->getWorkspace();
        $filter = new Query\BoolQuery();
        $filterQueries = $everyReaderOnly
            ? $this->assetSearch->createEveryReaderFilterQueries($workspace)
            : $this->assetSearch->createWorkspaceFilterQueries($workspace);
        foreach ($filterQueries as $filterQuery) {
            $filter->addFilter($filterQuery);
        }
        $filter->addFilter(self::createModelQuery((string) $embedding->getModel()));
        $filter->addMustNot(new Query\Terms('_id', [$asset->getId()]));

        $knn = new Knn('embedding', $embedding->getVector(), $limit);
        $knn->setK($limit);
        $knn->setFilter($filter);

        $query = new Query($knn);
        $query->setSize($limit);
        $query->setSource(false);

        $similarities = [];
        foreach ($this->index->search($query)->getResults() as $result) {
            // The score of the kNN search of a cosine field is (1 + cosine) / 2
            $similarities[(string) $result->getId()] = 2 * $result->getScore() - 1;
        }

        return $similarities;
    }

    /**
     * @param string[] $groupIds
     *
     * @return array{0: Asset[], 1: array<string, float>}
     *
     * @throws NoWorkspaceAllowedException
     */
    public function findSimilar(?string $userId, array $groupIds, Asset $asset, int $limit): array
    {
        $knn = $this->createKnnQuery($userId, $groupIds, $asset, max(100, $limit * 10));
        if (null === $knn) {
            return [[], []];
        }

        $query = new Query($knn);
        $query->setSize($limit);
        $query->setSource(false);

        $assets = [];
        $scores = [];
        /** @var HybridResult<Asset>[] $results */
        $results = $this->finder->findHybrid($query, $limit);
        foreach ($results as $result) {
            /** @var Asset $transformed */
            $transformed = $result->getTransformed();
            $assets[] = $transformed;
            $scores[$transformed->getId()] = $result->getResult()->getScore();
        }

        return [$assets, $scores];
    }

    /**
     * The assets nearest to an asset, itself excluded. Returns null if the asset has no embedding.
     *
     * @param string[]              $groupIds
     * @param Query\AbstractQuery[] $searchFilters see OPT_SEARCH_FILTERS
     *
     * @throws NoWorkspaceAllowedException
     */
    public function createKnnQuery(?string $userId, array $groupIds, Asset $asset, int $numCandidates = 100, array $searchFilters = []): ?Knn
    {
        $embedding = $this->assetEmbeddingManager->getAssetEmbedding($asset);
        if (null === $embedding) {
            return null;
        }

        return $this->createVectorKnnQuery(
            $userId,
            $groupIds,
            $embedding->getVector(),
            (string) $embedding->getModel(),
            $numCandidates,
            $searchFilters,
            $asset->getId(),
        );
    }

    /**
     * The assets nearest to a vector computed by the given model.
     *
     * @param string[]              $groupIds
     * @param float[]               $vector
     * @param Query\AbstractQuery[] $searchFilters see OPT_SEARCH_FILTERS
     *
     * @throws NoWorkspaceAllowedException
     */
    public function createVectorKnnQuery(
        ?string $userId,
        array $groupIds,
        array $vector,
        string $model,
        int $numCandidates = 100,
        array $searchFilters = [],
        ?string $excludedAssetId = null,
    ): Knn {
        // The base filters (ACL, attribute filter rules, trash, quarantine) MUST be applied within
        // the knn query (pre-filtering), otherwise the nearest neighbors would be computed over
        // documents the user cannot see. No search option: the trash and the quarantine are never shown.
        $filter = new Query\BoolQuery();
        foreach ($this->assetSearch->createBaseFilterQueries($userId, $groupIds) as $baseFilterQuery) {
            $filter->addFilter($baseFilterQuery);
        }
        $filter->addFilter(self::createModelQuery($model));
        foreach ($searchFilters as $searchFilter) {
            $filter->addFilter($searchFilter);
        }
        if (null !== $excludedAssetId) {
            $filter->addMustNot(new Query\Terms('_id', [$excludedAssetId]));
        }

        $knn = new Knn('embedding', $vector, $numCandidates);
        // Without k, Elasticsearch takes the size of the search: none for an aggregation-only
        // search (rejected), and only the current page for the hits, their total and the facets.
        $knn->setK($numCandidates);
        $knn->setFilter($filter);

        return $knn;
    }

    /**
     * The vectors of two models cannot be compared. The documents indexed before the model was
     * are accepted.
     */
    private static function createModelQuery(string $model): Query\BoolQuery
    {
        return new Query\BoolQuery()
            ->addShould(new Query\Term(['embeddingModel' => $model]))
            ->addShould(new Query\BoolQuery()->addMustNot(new Query\Exists('embeddingModel')))
            ->setMinimumShouldMatch(1);
    }
}
