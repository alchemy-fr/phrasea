<?php

declare(strict_types=1);

namespace App\Elasticsearch;

use Elastica\Index;

readonly class IndexCleaner
{
    public function __construct(
        private Index $assetIndex,
        private Index $collectionIndex,
        private PopulateWriteJournal $populateWriteJournal,
    ) {
    }

    public function removeWorkspaceFromIndex(string $workspaceId): void
    {
        foreach (['asset' => $this->assetIndex, 'collection' => $this->collectionIndex] as $indexName => $index) {
            $this->deleteByQuery($indexName, $index, [
                'term' => [
                    'workspaceId' => $workspaceId,
                ],
            ]);
        }
    }

    public function removeCollectionFromIndex(string $collectionId): void
    {
        $this->deleteByQuery('asset', $this->assetIndex, [
            'term' => [
                'referenceCollectionId' => $collectionId,
            ],
        ]);
        $this->deleteByQuery('collection', $this->collectionIndex, [
            'ids' => [
                'values' => [$collectionId],
            ],
        ]);
    }

    /**
     * Cleaning up an index is best-effort: the entity is already gone from the
     * database. `ignore_unavailable` covers an index that was never created (or
     * already dropped) and `conflicts=proceed` covers documents concurrently
     * reindexed — neither should abort a deletion.
     *
     * @param array<string, mixed> $query
     */
    private function deleteByQuery(string $indexName, Index $index, array $query): void
    {
        $this->populateWriteJournal->recordQuery($indexName, PopulateWriteJournal::QUERY_DELETE, ['query' => $query]);

        $index->deleteByQuery(['query' => $query], [
            'conflicts' => 'proceed',
            'ignore_unavailable' => true,
        ]);
    }
}
