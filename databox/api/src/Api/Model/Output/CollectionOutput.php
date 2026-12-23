<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

use ApiPlatform\Metadata\ApiProperty;
use App\Api\Model\Output\Traits\CapabilitiesDTOTrait;
use App\Api\Model\Output\Traits\CreatedAtDTOTrait;
use App\Api\Model\Output\Traits\ExtraMetadataDTOTrait;
use App\Api\Model\Output\Traits\UpdatedAtDTOTrait;
use App\Api\Serializer\FlatOutputInterface;
use App\Entity\Core\Asset;
use App\Entity\Core\Collection;
use App\Entity\Core\Workspace;
use Symfony\Component\Serializer\Attribute\Context;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\MaxDepth;

class CollectionOutput extends AbstractUuidOutput implements FlatOutputInterface
{
    use CreatedAtDTOTrait;
    use UpdatedAtDTOTrait;
    use CapabilitiesDTOTrait;
    use ExtraMetadataDTOTrait;

    /**
     * @var array<string, bool>
     */
    #[ApiProperty(jsonSchemaContext: [
        'type' => 'object',
        'properties' => [
            'edit' => 'boolean',
            'delete' => 'boolean',
            'editPermissions' => 'boolean',
        ],
    ])]
    #[Groups([Collection::GROUP_LIST, Workspace::GROUP_LIST])]
    protected array $capabilities = [];

    #[Groups([
        Collection::GROUP_LIST,
        Asset::GROUP_LIST,
        Workspace::GROUP_LIST,
        ResolveEntitiesOutput::GROUP_READ,
    ])]
    private ?string $name = null;

    #[Groups([
        Collection::GROUP_LIST,
    ])]
    public ?string $nameHighlight = null;

    #[Groups([
        Collection::GROUP_LIST,
        Asset::GROUP_LIST,
        Workspace::GROUP_LIST,
        ResolveEntitiesOutput::GROUP_READ,
    ])]
    public ?string $displayName = null;

    #[Groups([Collection::GROUP_LIST, Workspace::GROUP_LIST])]
    private ?string $ownerId = null;

    #[Groups([Collection::GROUP_READ])]
    public ?UserOutput $owner = null;

    #[Groups([Collection::GROUP_LIST, Workspace::GROUP_LIST])]
    private int $privacy;

    #[Groups([Collection::GROUP_LIST, Workspace::GROUP_LIST])]
    public ?int $inheritedPrivacy = null;

    #[Groups([Collection::GROUP_LIST, Workspace::GROUP_LIST])]
    public bool $shared;

    #[Groups([Collection::GROUP_LIST, Workspace::GROUP_LIST])]
    public bool $public;

    #[Groups([Collection::GROUP_ABSOLUTE_NAME])]
    public ?string $absolutePath = null;

    #[Groups([Collection::GROUP_ABSOLUTE_NAME])]
    public ?string $absoluteName = null;

    #[Groups([Collection::GROUP_ABSOLUTE_NAME])]
    public ?string $absoluteDisplayName = null;

    #[Groups([
        Collection::GROUP_READ,
        Asset::GROUP_LIST,
    ])]
    public ?string $parentId = null;

    #[Groups([
        Collection::GROUP_ASCENDANTS,
    ])]
    public ?Collection $parent = null;

    /**
     * @phpstan-var iterable<Collection>|null
     */
    #[MaxDepth(2)]
    #[Groups([Collection::GROUP_LIST, Collection::GROUP_CHILDREN, Workspace::GROUP_LIST])]
    private $children;

    /**
     * @phpstan-var Workspace|null
     */
    #[MaxDepth(1)]
    #[Groups([Collection::GROUP_LIST, Workspace::GROUP_LIST])]
    private $workspace;

    #[Groups([Collection::GROUP_LIST, Workspace::GROUP_LIST, Asset::GROUP_LIST])]
    #[MaxDepth(1)]
    #[Context(
        normalizationContext: ['groups' => [Collection::GROUP_LIST, Asset::GROUP_STORY, '_']],
    )]
    private ?Asset $storyAsset = null;

    /**
     * @var array<string, mixed>|null
     */
    #[Groups(['_'])]
    public ?array $relationExtraMetadata = null;

    /**
     * @var array<int, string>|null
     */
    #[Groups([Collection::GROUP_READ])]
    public ?array $topicSubscriptions = null;

    /**
     * @var array<string, array<string, mixed>>|null
     */
    #[Groups([Collection::GROUP_READ])]
    public ?array $translations = null;

    #[Groups([Collection::GROUP_LIST, Asset::GROUP_LIST])]
    public bool $deleted;

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): void
    {
        $this->name = $name;
    }

    public function getOwnerId(): ?string
    {
        return $this->ownerId;
    }

    public function setOwnerId(?string $ownerId): void
    {
        $this->ownerId = $ownerId;
    }

    public function setPrivacy(int $privacy): void
    {
        $this->privacy = $privacy;
    }

    public function getPrivacy(): int
    {
        return $this->privacy;
    }

    /**
     * @phpstan-return iterable<Collection>|null
     */
    public function getChildren()
    {
        return $this->children;
    }

    /**
     * @phpstan-param iterable<Collection> $children
     */
    public function setChildren($children): void
    {
        $this->children = $children;
    }

    /**
     * @phpstan-return Workspace|null
     */
    public function getWorkspace()
    {
        return $this->workspace;
    }

    /**
     * @phpstan-param Workspace|null $workspace
     */
    public function setWorkspace($workspace): void
    {
        $this->workspace = $workspace;
    }

    public function getStoryAsset(): ?Asset
    {
        return $this->storyAsset;
    }

    public function setStoryAsset(?Asset $storyAsset): void
    {
        $this->storyAsset = $storyAsset;
    }
}
