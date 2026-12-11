<?php

declare(strict_types=1);

namespace App\Doctrine\Listener;

use Alchemy\MessengerBundle\Listener\PostFlushStack;
use App\Consumer\Handler\Hierarchy\EntityHierarchyChanged;
use App\Entity\Core\AttributeEntity;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * An entity moved in its list hierarchy: its branch and the assets holding one of its entities are reindexed,
 * asynchronously (their indexed ancestors change).
 */
#[AsDoctrineListener(Events::onFlush)]
final readonly class EntityHierarchyMoveListener
{
    public function __construct(
        private PostFlushStack $postFlushStack,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $uow = $args->getObjectManager()->getUnitOfWork();

        $moved = [];
        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            if ($entity instanceof AttributeEntity) {
                $changeSet = $uow->getEntityChangeSet($entity);
                if (\array_key_exists('parent', $changeSet) || \array_key_exists('hierarchyDepth', $changeSet) || \array_key_exists('placeholder', $changeSet)) {
                    $moved[$entity->getWorkspaceId()][$entity->getListId()][] = $entity->getId();
                }
            }
        }
        foreach ($moved as $workspaceId => $lists) {
            foreach ($lists as $listId => $entityIds) {
                $this->postFlushStack->addBusMessage(new EntityHierarchyChanged($workspaceId, $listId, $entityIds));
            }
        }
    }
}
