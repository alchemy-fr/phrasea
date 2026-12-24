<?php

declare(strict_types=1);

namespace App\Service\User;

/**
 * Loads users with as few requests to the IdP as possible: UserRepositoryInterface::getUser()
 * then reads each of them from its cache.
 *
 * Only an optimisation: it gives up silently when the IdP is unavailable.
 */
final readonly class UserPreloader
{
    private const int BATCH_SIZE = 100;

    public function __construct(
        private IdentityLookup $identityLookup,
    ) {
    }

    /**
     * @param array<string|null> $userIds
     */
    public function preload(array $userIds): void
    {
        $userIds = array_values(array_unique(array_filter($userIds)));
        if (count($userIds) < 2) {
            return;
        }

        try {
            foreach (array_chunk($userIds, self::BATCH_SIZE) as $ids) {
                $this->identityLookup->getUsersByIds($ids);
            }
        } catch (IdentityUnavailableException) {
        }
    }
}
