<?php

declare(strict_types=1);

namespace App\Doctrine\Listener;

use Alchemy\MessengerBundle\Listener\PostFlushStack;
use App\Attribute\Hierarchy\EntityListFlattener;
use App\Entity\Core\EntityList;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PreUpdateEventArgs;
use Doctrine\ORM\Events;

/**
 * A list no longer flagged as a hierarchy gets flattened, once flushed.
 */
#[AsEntityListener(event: Events::preUpdate, method: 'preUpdate', lazy: true, entity: EntityList::class)]
final readonly class EntityListHierarchyListener
{
    public function __construct(
        private EntityListFlattener $flattener,
        private PostFlushStack $postFlushStack,
    ) {
    }

    public function preUpdate(EntityList $list, PreUpdateEventArgs $args): void
    {
        if ($list->isHierarchy() || !$args->hasChangedField('options') || !EntityList::isHierarchyOption($args->getOldValue('options'))) {
            return;
        }

        $listId = $list->getId();
        $workspaceId = $list->getWorkspaceId();
        $this->postFlushStack->addCallback(fn () => $this->flattener->flatten($listId, $workspaceId));
    }
}
