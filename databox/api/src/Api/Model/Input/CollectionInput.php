<?php

declare(strict_types=1);

namespace App\Api\Model\Input;

use App\Api\Model\Output\Traits\ExtraMetadataDTOTrait;
use App\Entity\Core\Collection;
use App\Entity\Core\Workspace;
use App\Entity\Core\WorkspaceItemPrivacyInterface;
use Symfony\Component\Validator\Constraints as Assert;

class CollectionInput extends AbstractOwnerIdInput
{
    use ExtraMetadataDTOTrait;

    public ?string $name = null;

    #[Assert\Choice(choices: [
        WorkspaceItemPrivacyInterface::SECRET,
        WorkspaceItemPrivacyInterface::PRIVATE_IN_WORKSPACE,
        WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE,
        WorkspaceItemPrivacyInterface::PRIVATE,
        WorkspaceItemPrivacyInterface::PUBLIC_FOR_USERS,
        WorkspaceItemPrivacyInterface::PUBLIC,
    ])]
    public ?int $privacy = null;

    public ?string $privacyLabel = null;

    public ?string $key = null;

    /**
     * @var Workspace|null
     */
    public $workspace;

    public ?Collection $parent = null;

    /**
     * @var array<string, array<string, string|null>>|null
     */
    public ?array $translations = null;
}
