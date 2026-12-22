<?php

declare(strict_types=1);

namespace App\Service\Log;

/**
 * What a user may see of the "data" of audit log entries (see AuditLogRedactor), decided beforehand:
 * reading it checks no right.
 */
final readonly class AuditLogVisibility
{
    /**
     * @param bool                    $full          everything, as an admin
     * @param array<string, string[]> $definitionIds the visible attribute definitions, by asset ID
     * @param string[]                $collectionIds the readable collections
     */
    public function __construct(
        public bool $full,
        private array $definitionIds = [],
        private array $collectionIds = [],
    ) {
    }

    public function isDefinitionVisible(?string $assetId, mixed $definitionId): bool
    {
        return $this->full || in_array($definitionId, $this->definitionIds[$assetId ?? ''] ?? [], true);
    }

    public function isCollectionReadable(mixed $collectionId): bool
    {
        return $this->full || in_array($collectionId, $this->collectionIds, true);
    }
}
