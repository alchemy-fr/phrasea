<?php

declare(strict_types=1);

namespace App\Elasticsearch;

use Elastica\Index;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

readonly class IndexCleaner
{
    /**
     * A request answers once its documents are deleted, and the client gives up after 30 seconds:
     * the million assets of a workspace are deleted in several requests, each one far below that.
     */
    private const int MAX_DOCS_PER_REQUEST = 50_000;

    public function __construct(
        private Index $assetIndex,
        private Index $collectionIndex,
        private Index $attributeEntityIndex,
        #[Autowire(service: 'fos_elastica.index.asset_data_template')]
        private Index $assetDataTemplateIndex,
        #[Autowire(service: 'fos_elastica.index.face')]
        private Index $faceIndex,
        private PopulateWriteJournal $populateWriteJournal,
    ) {
    }

    public function removeWorkspaceFromIndex(string $workspaceId): void
    {
        foreach ([
            'asset' => $this->assetIndex,
            'collection' => $this->collectionIndex,
            'attribute_entity' => $this->attributeEntityIndex,
            'asset_data_template' => $this->assetDataTemplateIndex,
        ] as $indexName => $index) {
            $this->deleteByQuery($indexName, $index, [
                'term' => [
                    'workspaceId' => $workspaceId,
                ],
            ]);
        }
    }

    /**
     * Removes the faces of the given attribute definitions: a face document does not hold its workspace.
     *
     * @param string[] $definitionIds
     */
    public function removeFacesFromIndex(array $definitionIds): void
    {
        if ([] === $definitionIds) {
            return;
        }

        $this->deleteByQuery('face', $this->faceIndex, [
            'terms' => [
                'definitionId' => array_values($definitionIds),
            ],
        ]);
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

        do {
            $deleted = $index->deleteByQuery(['query' => $query], [
                'conflicts' => 'proceed',
                'ignore_unavailable' => true,
                'max_docs' => self::MAX_DOCS_PER_REQUEST,
                // The next request must not find the documents of this one again
                'refresh' => true,
            ])->getData()['deleted'] ?? 0;
        } while ($deleted >= self::MAX_DOCS_PER_REQUEST);
    }
}
