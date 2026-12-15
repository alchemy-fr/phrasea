<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Hierarchy;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;

/**
 * An entity list is no longer flagged as a hierarchy: its hierarchy is to be flattened.
 */
#[MessengerMessage('p2')]
final readonly class EntityListHierarchyDisabled
{
    public function __construct(
        private string $workspaceId,
        private string $listId,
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
}
