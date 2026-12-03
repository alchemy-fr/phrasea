<?php

declare(strict_types=1);

namespace App\Elasticsearch;

use Alchemy\ESBundle\Indexer\IndexPersister;
use App\Entity\Core\Asset;
use Doctrine\ORM\EntityManagerInterface;
use Elastica\Index;
use Elastica\Query;
use Elastica\Scroll;
use Ramsey\Uuid\Uuid;

/**
 * Removes from the asset index the documents whose asset no longer exists in the database
 * (failed deletion, lost indexing message, deleted workspace…), which a reindexation alone
 * never removes.
 *
 * An asset row exists whatever its deletedAt: soft-deleted assets stay indexed (their deletion
 * flag is in their document), only the documents without a row are removed.
 */
final readonly class AssetIndexOrphanCleaner
{
    private const int PAGE_SIZE = 1000;

    public function __construct(
        private Index $assetIndex,
        private EntityManagerInterface $em,
        private IndexPersister $indexPersister,
    ) {
    }

    /**
     * @return int the number of documents removed
     */
    public function removeOrphans(?string $assetId = null, ?string $workspaceId = null): int
    {
        // The documents the reindexation has just written must be visible to the scroll
        $this->assetIndex->refresh();

        $query = new Query($this->createFilter($assetId, $workspaceId));
        $query->setSize(self::PAGE_SIZE);
        $query->setSource(false);
        // The scroll stops after the pages of the total hits, which ES caps at 10000 by default
        $query->setTrackTotalHits(true);

        $removed = 0;
        foreach (new Scroll($this->assetIndex->createSearch($query), '1m') as $resultSet) {
            $ids = array_map(static fn ($result): string => (string) $result->getId(), $resultSet->getResults());
            if (empty($ids)) {
                continue;
            }

            $orphanIds = array_values(array_diff($ids, $this->getExistingIds($ids)));
            if (!empty($orphanIds)) {
                $this->indexPersister->deleteManyByIdentifiers(Asset::class, $orphanIds);
                $removed += count($orphanIds);
            }
        }

        return $removed;
    }

    private function createFilter(?string $assetId, ?string $workspaceId): Query\AbstractQuery
    {
        $filters = [];
        if (null !== $assetId) {
            $filters[] = new Query\Ids([$assetId]);
        }
        if (null !== $workspaceId) {
            $filters[] = new Query\Term(['workspaceId' => $workspaceId]);
        }

        if (empty($filters)) {
            return new Query\MatchAll();
        }

        $bool = new Query\BoolQuery();
        foreach ($filters as $filter) {
            $bool->addFilter($filter);
        }

        return $bool;
    }

    /**
     * @param string[] $ids
     *
     * @return string[]
     */
    private function getExistingIds(array $ids): array
    {
        // An ID which is not a UUID has no row, and would make the query fail on PostgreSQL
        $ids = array_values(array_filter($ids, Uuid::isValid(...)));
        if (empty($ids)) {
            return [];
        }

        return array_map(strval(...), $this->em->createQueryBuilder()
            ->select('a.id')
            ->from(Asset::class, 'a')
            ->andWhere('a.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getSingleColumnResult());
    }
}
