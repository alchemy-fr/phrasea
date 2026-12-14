<?php

declare(strict_types=1);

namespace App\Doctrine\Listener;

use Alchemy\MessengerBundle\Listener\PostFlushStack;
use App\Consumer\Handler\Hierarchy\EntityHierarchyChanged;
use App\Entity\Core\AttributeEntity;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Service\ResetInterface;

/**
 * An entity moved in its list hierarchy: its branch and the assets holding one of its entities are reindexed,
 * asynchronously (their indexed ancestors change). The entities moved by a flush share one message per list.
 */
#[AsEntityListener(event: Events::preUpdate, method: 'preUpdate', lazy: true, entity: AttributeEntity::class)]
final class EntityHierarchyMoveListener implements ResetInterface
{
    /**
     * @var array<string, array<string, list<string>>> workspace ID => list ID => IDs of the moved entities
     */
    private array $moved = [];

    public function __construct(
        private readonly PostFlushStack $postFlushStack,
        private readonly MessageBusInterface $bus,
    ) {
    }

    public function preUpdate(AttributeEntity $entity, PreUpdateEventArgs $args): void
    {
        if (!$args->hasChangedField('parent') && !$args->hasChangedField('hierarchyDepth') && !$args->hasChangedField('placeholder')) {
            return;
        }

        $this->moved[$entity->getWorkspaceId()][$entity->getListId()][] = $entity->getId();
        // Stacked for each entity: the stack may drop the callbacks of a unit of work that failed, the first one
        // left dispatches everything
        $this->postFlushStack->addCallback($this->dispatchMoved(...));
    }

    #[\Override]
    public function reset(): void
    {
        $this->moved = [];
    }

    private function dispatchMoved(): void
    {
        $moved = $this->moved;
        $this->moved = [];
        foreach ($moved as $workspaceId => $lists) {
            foreach ($lists as $listId => $entityIds) {
                $this->bus->dispatch(new EntityHierarchyChanged($workspaceId, $listId, array_values(array_unique($entityIds))));
            }
        }
    }
}
