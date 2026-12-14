<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Hierarchy;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;

/**
 * Entities moved in the hierarchy of a list (their subtrees included), or every entity of the list.
 */
#[MessengerMessage('p2')]
final readonly class EntityHierarchyChanged
{
    /**
     * @param string[]|null $entityIds null: every entity of the list
     */
    public function __construct(
        private string $workspaceId,
        private string $listId,
        private ?array $entityIds,
    ) {
    }

    public function getWorkspaceId(): string
    {
        return $this->workspaceId;
    }

    public function getListId(): string
    {
        return $this->listId;
    }

    /**
     * @return string[]|null
     */
    public function getEntityIds(): ?array
    {
        return $this->entityIds;
    }
}
