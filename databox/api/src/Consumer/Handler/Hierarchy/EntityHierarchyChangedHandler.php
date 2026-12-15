<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Hierarchy;

use Alchemy\ESBundle\Indexer\Operation;
use Alchemy\ESBundle\Indexer\SearchIndexer;
use App\Elasticsearch\EntityValueAssetFinder;
use App\Entity\Core\Asset;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use App\Repository\Core\AttributeDefinitionRepository;
use App\Repository\Core\AttributeEntityRepository;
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
        private AttributeDefinitionRepository $attributeDefinitionRepository,
        private EntityValueAssetFinder $assetFinder,
        private SearchIndexer $searchIndexer,
    ) {
    }

    public function __invoke(EntityHierarchyChanged $message): void
    {
        $movedIds = $message->getEntityIds();
        $entityIds = null !== $movedIds
            ? $this->attributeEntityRepository->getDescendantIds($movedIds)
            : $this->attributeEntityRepository->getListEntityIds($message->getListId());
        foreach (array_chunk($entityIds, self::CHUNK_SIZE) as $chunk) {
            $this->searchIndexer->scheduleObjectsIndex(AttributeEntity::class, $chunk, Operation::Upsert);
        }

        $definitionIds = array_map(
            fn (AttributeDefinition $definition): string => $definition->getId(),
            $this->attributeDefinitionRepository->getWorkspaceDefinitionOfEntity($message->getWorkspaceId(), $message->getListId()),
        );
        foreach ($this->assetFinder->iterateAssetIds($definitionIds, null !== $movedIds ? $entityIds : null) as $assetIds) {
            foreach (array_chunk($assetIds, self::CHUNK_SIZE) as $chunk) {
                $this->searchIndexer->scheduleObjectsIndex(Asset::class, $chunk, Operation::Upsert);
            }
        }
    }
}
