<?php

declare(strict_types=1);

namespace App\Api\Model\Input;

use App\Entity\Core\AssetPolicy\AssetPolicy;
use App\Service\Asset\AssetPolicy\AssetPolicyManager;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

final class AssetPolicyInput
{
    #[Groups([AssetPolicy::GROUP_WRITE])]
    #[Assert\NotBlank(groups: ['create'])]
    public ?string $name = null;

    #[Groups([AssetPolicy::GROUP_WRITE])]
    public ?bool $enabled = null;

    /**
     * @var string[]|null
     */
    #[Groups([AssetPolicy::GROUP_WRITE])]
    #[Assert\Count(max: 30)]
    public ?array $users = null;

    /**
     * @var string[]|null
     */
    #[Groups([AssetPolicy::GROUP_WRITE])]
    #[Assert\Count(max: 30)]
    public ?array $groups = null;

    #[Groups([AssetPolicy::GROUP_WRITE])]
    #[Assert\NotNull(groups: ['create'])]
    public ?string $workspace = null;

    /**
     * @var list<array<string, mixed>>|null
     */
    #[Groups([AssetPolicy::GROUP_WRITE])]
    #[Assert\NotNull(groups: ['create'])]
    #[Assert\Count(min: 0, max: 100)]
    public ?array $conditions = null;

    /**
     * @var list<array<string, mixed>>|null
     */
    #[Groups([AssetPolicy::GROUP_WRITE])]
    #[Assert\NotNull(groups: ['create'])]
    #[Assert\Count(min: 1, max: 100)]
    public ?array $actions = null;

    #[Assert\Callback(groups: ['create'])]
    public function validate(ExecutionContextInterface $context): void
    {
        if (empty($this->users) && empty($this->groups)) {
            $context->buildViolation('At least one user or one group is required.')
                ->atPath('users')
                ->addViolation();
        }
    }

    /**
     * Unknown actions are kept but ignored, the known ones must name their definition.
     */
    #[Assert\Callback]
    public function validateActions(ExecutionContextInterface $context): void
    {
        foreach ($this->actions ?? [] as $i => $action) {
            if (!\is_string($action['action'] ?? null)) {
                $context->buildViolation('An action must have an "action" name.')
                    ->atPath(sprintf('actions[%s]', $i))
                    ->addViolation();

                continue;
            }

            if (\in_array($action['action'], AssetPolicyManager::ACTIONS, true)
                && (!\is_string($action['definitionId'] ?? null) || '' === $action['definitionId'])) {
                $context->buildViolation(sprintf('The "%s" action requires a "definitionId".', $action['action']))
                    ->atPath(sprintf('actions[%s].definitionId', $i))
                    ->addViolation();
            }
        }
    }
}
