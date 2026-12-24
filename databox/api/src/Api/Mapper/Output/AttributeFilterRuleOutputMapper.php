<?php

declare(strict_types=1);

namespace App\Api\Mapper\Output;

use App\Api\Model\Output\AttributeFilterRuleOutput;
use App\Entity\Core\AttributeFilterRule;
use App\Service\User\IdentityLookup;
use App\Service\User\IdentityUnavailableException;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: AttributeFilterRuleOutput::class)]
final readonly class AttributeFilterRuleOutputMapper implements OutputMapperInterface
{
    public function __construct(
        private IdentityLookup $identityLookup,
    ) {
    }

    public function supports(object $data): bool
    {
        return $data instanceof AttributeFilterRule;
    }

    /**
     * @param AttributeFilterRule $data
     */
    public function map(object $data, array $context = []): object
    {
        $output = new AttributeFilterRuleOutput();
        $output->setId($data->getId());
        $output->setCreatedAt($data->getCreatedAt());
        $output->setWorkspaceId($data->getWorkspaceId());
        $output->setCondition($data->getCondition());

        $output->setUsers(array_map(function (string $userId): array {
            try {
                $user = $this->identityLookup->getUser($userId);
                $name = $user ? $user['username'] : 'User not found';
            } catch (IdentityUnavailableException) {
                $name = $userId;
            }

            return [
                'id' => $userId,
                'name' => $name,
            ];
        }, $data->getUserIds()));

        $output->setGroups(array_map(function (string $groupId): array {
            try {
                $group = $this->identityLookup->getGroup($groupId);
                $name = $group ? $group['name'] : 'Group not found';
            } catch (IdentityUnavailableException) {
                $name = $groupId;
            }

            return [
                'id' => $groupId,
                'name' => $name,
            ];
        }, $data->getGroupIds()));

        return $output;
    }
}
