<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Hierarchy;

use Alchemy\ESBundle\Indexer\Operation;
use Alchemy\ESBundle\Indexer\SearchIndexer;
use App\Entity\Core\Asset;
use App\Entity\Core\AttributeEntity;
use App\Repository\Core\AttributeEntityRepository;
use App\Repository\Core\AttributeRepository;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Targeted reindexing after a hierarchy change: the moved entities (for their parent, depth and ancestors)
 * and the assets holding one of them, whose indexed entity branches change.
 */
#[AsMessageHandler]
final readonly class EntityHierarchyChangedHandler
{
    private const int CHUNK_SIZE = 200;

    public function __construct(
        private AttributeEntityRepository $attributeEntityRepository,
        private AttributeRepository $attributeRepository,
        private SearchIndexer $searchIndexer,
    ) {
    }

    public function __invoke(EntityHierarchyChanged $message): void
    {
        $entityIds = $this->attributeEntityRepository->getDescendantIds($message->getEntityIds());
        foreach (array_chunk($entityIds, self::CHUNK_SIZE) as $chunk) {
            $this->searchIndexer->scheduleObjectsIndex(AttributeEntity::class, $chunk, Operation::Upsert);
        }

        $assetIds = [];
        foreach ($this->attributeRepository->iterateAssetIdsByAttributeEntities(
            $message->getWorkspaceId(),
            $message->getListId(),
            $entityIds,
        ) as $assetId) {
            $assetIds[] = $assetId;
            if (\count($assetIds) >= self::CHUNK_SIZE) {
                $this->searchIndexer->scheduleObjectsIndex(Asset::class, $assetIds, Operation::Upsert);
                $assetIds = [];
            }
        }

        if (!empty($assetIds)) {
            $this->searchIndexer->scheduleObjectsIndex(Asset::class, $assetIds, Operation::Upsert);
        }
    }
}
