<?php

declare(strict_types=1);

namespace App\Api\Model\Input;

use App\Api\Model\Input\Attribute\AttributeInput;
use App\Api\Model\Output\Traits\ExtraMetadataDTOTrait;
use App\Entity\Core\Collection;
use App\Entity\Core\Workspace;
use App\Entity\Core\WorkspaceItemPrivacyInterface;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

class AssetInput extends AbstractOwnerIdInput
{
    use UploadInputTrait;
    use ExtraMetadataDTOTrait;

    #[Assert\Length(max: 255)]
    public ?string $name = null;
    public ?string $externalId = null;
    public ?string $trackingId = null;
    public ?string $key = null;

    #[Assert\Choice(choices: [
        WorkspaceItemPrivacyInterface::SECRET,
        WorkspaceItemPrivacyInterface::PRIVATE_IN_WORKSPACE,
        WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE,
        WorkspaceItemPrivacyInterface::PRIVATE,
        WorkspaceItemPrivacyInterface::PUBLIC_FOR_USERS,
        WorkspaceItemPrivacyInterface::PUBLIC,
    ])]
    public ?int $privacy = null;
    public ?int $sequence = null;

    public ?string $privacyLabel = null;

    /**
     * @var Workspace|null
     */
    public $workspace;

    public ?Collection $collection = null;

    /**
     * @var string[]|null
     */
    public ?array $destinations = null;

    /**
     * @var AttributeInput[]
     */
    public ?array $attributes = null;

    /**
     * @var AssetRelationshipInput|null
     */
    #[Assert\Valid]
    public $relationship;

    /**
     * @var AssetRenditionInput[]
     */
    #[Assert\Valid]
    public ?array $renditions = null;

    /**
     * @var array<string, mixed>|null
     */
    #[Groups(['_'])]
    public ?array $relationExtraMetadata = null;

    public ?bool $isStory = null;

    public ?AssetStoryInput $story = null;

    /**
     * Story creation only: IDs of existing assets added to the story, in this order.
     *
     * @var string[]|null
     */
    #[Assert\All([new Assert\Type('string'), new Assert\NotBlank()])]
    public ?array $storyAssets = null;

    /**
     * Story creation only: ID of the asset (one of storyAssets) whose source file becomes the story cover.
     */
    public ?string $storyCover = null;

    /**
     * Region of interest of the source file (time ranges of a video or an audio, crop of an image
     * or a video): `null` or `{}` remove it, an omitted key leaves it unchanged.
     * Removed when the source file changes, unless given in the same request.
     */
    #[Assert\Valid]
    public ?MediaClipInput $roi = null;

    /**
     * ID of the source file the client last read: the request is refused with a 409 Conflict
     * when the asset has another source since, so that a stale copy never replaces a newer file.
     */
    public ?string $expectedSourceId = null;
}
