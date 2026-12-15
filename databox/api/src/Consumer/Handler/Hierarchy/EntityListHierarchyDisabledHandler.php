<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Hierarchy;

use App\Attribute\Hierarchy\EntityListFlattener;
use App\Entity\Core\EntityList;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Flattens the list, unless it was flagged as a hierarchy again meanwhile: its hierarchy is then kept as it is.
 */
#[AsMessageHandler]
final readonly class EntityListHierarchyDisabledHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private EntityListFlattener $flattener,
    ) {
    }

    public function __invoke(EntityListHierarchyDisabled $message): void
    {
        $list = $this->em->find(EntityList::class, $message->getListId());
        if (!$list instanceof EntityList || $list->isHierarchy()) {
            return;
        }

        $this->flattener->flatten($message->getListId(), $message->getWorkspaceId());
    }
}
