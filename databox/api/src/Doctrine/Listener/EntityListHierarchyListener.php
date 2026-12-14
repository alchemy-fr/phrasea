<?php

declare(strict_types=1);

namespace App\Doctrine\Listener;

use App\Attribute\Hierarchy\EntityListFlattener;
use App\Entity\Core\EntityList;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Events;

/**
 * A list no longer flagged as a hierarchy gets flattened, once flushed.
 */
#[AsDoctrineListener(Events::onFlush)]
#[AsDoctrineListener(Events::postFlush)]
final class EntityListHierarchyListener
{
    /**
     * @var array<string, string> list ID => workspace ID, of the lists to flatten
     */
    private array $lists = [];

    public function __construct(
        private readonly EntityListFlattener $flattener,
    ) {
    }

    public function onFlush(OnFlushEventArgs $args): void
    {
        $uow = $args->getObjectManager()->getUnitOfWork();
        foreach ($uow->getScheduledEntityUpdates() as $entity) {
            if (!$entity instanceof EntityList || $entity->isHierarchy()) {
                continue;
            }
            /** @var array{0: ?array<string, mixed>, 1: ?array<string, mixed>}|null $change */
            $change = $uow->getEntityChangeSet($entity)['options'] ?? null;
            $old = $change[0] ?? null;
            if (EntityList::isHierarchyOption($old)) {
                $this->lists[$entity->getId()] = $entity->getWorkspaceId();
            }
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $lists = $this->lists;
        $this->lists = [];
        foreach ($lists as $listId => $workspaceId) {
            $this->flattener->flatten($listId, $workspaceId);
        }
    }
}
