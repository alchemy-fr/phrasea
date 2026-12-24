<?php

declare(strict_types=1);

namespace App\Api\Mapper\Output;

use App\Api\Model\Output\GroupOutput;
use App\Service\User\IdentityLookup;
use App\Service\User\IdentityUnavailableException;
use Symfony\Contracts\Service\Attribute\Required;

trait GroupOutputTrait
{
    private IdentityLookup $groupIdentityLookup;

    /**
     * When the identity provider is unavailable, the group is named by its identifier.
     */
    protected function transformGroup(?string $groupId): ?GroupOutput
    {
        if (null === $groupId) {
            return null;
        }

        $output = new GroupOutput();
        $output->id = $groupId;

        try {
            $group = $this->groupIdentityLookup->getGroup($groupId);
        } catch (IdentityUnavailableException) {
            $output->name = $groupId;

            return $output;
        }

        if (null !== $group) {
            $output->name = $group['name'];
        } else {
            $output->name = 'Group not found';
            $output->removed = true;
        }

        return $output;
    }

    /**
     * Named after the trait: a class using UserOutputTrait too gets one setter per trait.
     */
    #[Required]
    public function setGroupIdentityLookup(IdentityLookup $identityLookup): void
    {
        $this->groupIdentityLookup = $identityLookup;
    }
}
