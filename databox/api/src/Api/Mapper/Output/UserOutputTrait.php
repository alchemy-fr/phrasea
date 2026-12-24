<?php

declare(strict_types=1);

namespace App\Api\Mapper\Output;

use App\Api\Model\Output\UserOutput;
use App\Service\User\IdentityLookup;
use App\Service\User\IdentityUnavailableException;
use Symfony\Contracts\Service\Attribute\Required;

trait UserOutputTrait
{
    private IdentityLookup $userIdentityLookup;

    /**
     * When the identity provider is unavailable, the user is named by its identifier.
     */
    protected function transformUser(?string $userId): ?UserOutput
    {
        if (null === $userId) {
            return null;
        }

        $output = new UserOutput();
        $output->id = $userId;

        try {
            $user = $this->userIdentityLookup->getUser($userId);
        } catch (IdentityUnavailableException) {
            $output->username = $userId;
            $output->displayName = $userId;

            return $output;
        }

        if (null !== $user) {
            $output->username = $user['username'];
            $output->firstName = $user['firstName'] ?? null;
            $output->lastName = $user['lastName'] ?? null;
            $output->displayName = trim(sprintf('%s %s', $output->firstName ?? '', $output->lastName ?? '')) ?: $output->username;
        } else {
            $output->username = 'User not found';
            $output->displayName = $output->username;
            $output->removed = true;
        }

        return $output;
    }

    #[Required]
    public function setIdentityLookup(IdentityLookup $identityLookup): void
    {
        $this->userIdentityLookup = $identityLookup;
    }
}
