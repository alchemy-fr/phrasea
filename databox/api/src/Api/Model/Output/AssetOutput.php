<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

use Alchemy\WebhookBundle\Normalizer\WebhookSerializationInterface;
use ApiPlatform\Metadata\ApiProperty;
use App\Api\Filter\Group\GroupValue;
use App\Api\Model\Output\Traits\CapabilitiesDTOTrait;
use App\Api\Model\Output\Traits\CreatedAtDTOTrait;
use App\Api\Model\Output\Traits\ExtraMetadataDTOTrait;
use App\Api\Model\Output\Traits\UpdatedAtDTOTrait;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetAttachment;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\AssetStatusEnum;
use App\Entity\Core\Attribute;
use App\Entity\Core\Collection;
use App\Entity\Core\Share;
use App\Entity\Core\Workspace;
use App\Entity\Discussion\Thread;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\MaxDepth;

class AssetOutput extends AbstractUuidOutput
{
    use CreatedAtDTOTrait;
    use UpdatedAtDTOTrait;
    use CapabilitiesDTOTrait;
    use ExtraMetadataDTOTrait;

    #[Groups(['_', Asset::GROUP_LIST])]
    #[ApiProperty(identifier: true)]
    #[\Override]
    protected string $id;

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
    #[Groups([Asset::GROUP_LIST])]
    protected array $capabilities = [];

    /**
     * @var AttributeOutput[]
     *
     * @phpstan-var Attribute[]|null
     */
    #[Groups([Asset::GROUP_LIST, Share::GROUP_PUBLIC_READ])]
    protected ?array $attributes = null;

    /**
     * @var AssetAttachment[]|null
     */
    #[Groups([Asset::GROUP_READ])]
    #[MaxDepth(1)]
    public ?array $attachments = null;

    #[Groups([
        Asset::GROUP_LIST,
        Asset::GROUP_STORY,
        WebhookSerializationInterface::DEFAULT_GROUP,
        Share::GROUP_READ,
        Share::GROUP_PUBLIC_READ,
        ResolveEntitiesOutput::GROUP_READ,
    ])]
    private ?string $name = null;

    #[Groups([Asset::GROUP_LIST])]
    private ?string $nameHighlight = null;

    #[Groups([Asset::GROUP_READ])]
    public ?Thread $thread = null;

    #[Groups([Asset::GROUP_LIST])]
    public ?string $threadKey = null;

    #[Groups([Asset::GROUP_LIST, WebhookSerializationInterface::DEFAULT_GROUP])]
    private int $privacy;

    #[Groups([Asset::GROUP_LIST, WebhookSerializationInterface::DEFAULT_GROUP])]
    public bool $deleted;

    /**
     * @phpstan-var Workspace|null
     */
    #[Groups([Asset::GROUP_LIST, WebhookSerializationInterface::DEFAULT_GROUP])]
    private $workspace;

    #[Groups([Asset::GROUP_LIST])]
    public ?Collection $storyCollection = null;

    #[Groups([Asset::GROUP_LIST])]
    public ?UserOutput $owner = null;

    /**
     * @phpstan-var Collection|null
     */
    #[Groups([Asset::GROUP_LIST])]
    public $referenceCollection;

    /**
     * @phpstan-var list<Collection>
     */
    #[Groups([Asset::GROUP_LIST])]
    private array $collections;

    /**
     * The rendition used as source: absent when it cannot be read.
     *
     * @var AssetRenditionOutput|null
     *
     * @phpstan-var AssetRendition|null
     */
    #[Groups([Asset::GROUP_LIST, Share::GROUP_PUBLIC_READ])]
    private ?AssetRendition $source = null;

    /**
     * @var AssetRenditionOutput|null
     *
     * @phpstan-var AssetRendition|null
     */
    #[Groups([Asset::GROUP_LIST, Share::GROUP_PUBLIC_READ])]
    private ?AssetRendition $main = null;

    /**
     * @var AssetRenditionOutput|null
     *
     * @phpstan-var AssetRendition|null
     */
    #[Groups([Asset::GROUP_LIST, Share::GROUP_PUBLIC_READ])]
    private ?AssetRendition $preview = null;

    /**
     * @var AssetRenditionOutput|null
     *
     * @phpstan-var AssetRendition|null
     */
    #[Groups([Asset::GROUP_LIST, Share::GROUP_READ, Share::GROUP_PUBLIC_READ, ResolveEntitiesOutput::GROUP_READ])]
    private ?AssetRendition $thumbnail = null;

    #[Groups([Asset::GROUP_LIST])]
    public ?string $webUrl = null;

    /**
     * @var AssetRenditionOutput|null
     *
     * @phpstan-var AssetRendition|null
     */
    #[Groups([Asset::GROUP_LIST, Share::GROUP_PUBLIC_READ])]
    private ?AssetRendition $animatedThumbnail = null;

    #[Groups(['dates'])]
    public \DateTimeImmutable $editedAt;

    #[Groups(['dates'])]
    public \DateTimeImmutable $attributesEditedAt;

    /**
     * @var array<int, string>|null
     */
    #[Groups([Asset::GROUP_READ])]
    public ?array $topicSubscriptions = null;

    #[Groups([Asset::GROUP_READ])]
    public ?string $trackingId = null;

    #[Groups([Asset::GROUP_READ])]
    public ?string $externalId = null;

    #[Groups([Asset::GROUP_LIST])]
    public ?string $resolvedTrackingId = null;

    #[Groups([Asset::GROUP_LIST])]
    public ?AssetStatusEnum $status = null;

    /**
     * Region of interest: time ranges and/or crop of the source file.
     *
     * @var array{timeRanges?: list<array{s: float, e: float}>, crop?: array{x: float, y: float, w: float, h: float}}|null
     */
    #[Groups([Asset::GROUP_LIST, Asset::GROUP_READ])]
    public ?array $roi = null;

    /**
     * Used for result grouping.
     */
    #[Groups(['_'])]
    private ?GroupValue $groupValue = null;

    public function getMain(): ?AssetRendition
    {
        return $this->main;
    }

    public function setMain(?AssetRendition $main): void
    {
        $this->main = $main;
    }

    public function getPreview(): ?AssetRendition
    {
        return $this->preview;
    }

    public function setPreview(?AssetRendition $preview): void
    {
        $this->preview = $preview;
    }

    public function getThumbnail(): ?AssetRendition
    {
        return $this->thumbnail;
    }

    public function setThumbnail(?AssetRendition $thumbnail): void
    {
        $this->thumbnail = $thumbnail;
    }

    public function getAnimatedThumbnail(): ?AssetRendition
    {
        return $this->animatedThumbnail;
    }

    public function setAnimatedThumbnail(?AssetRendition $animatedThumbnail): void
    {
        $this->animatedThumbnail = $animatedThumbnail;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): void
    {
        $this->name = $name;
    }

    public function getPrivacy(): int
    {
        return $this->privacy;
    }

    public function setPrivacy(int $privacy): void
    {
        $this->privacy = $privacy;
    }

    /**
     * @phpstan-return list<Collection>
     */
    public function getCollections(): array
    {
        return $this->collections;
    }

    /**
     * @phpstan-param list<Collection> $collections
     */
    public function setCollections(array $collections): void
    {
        $this->collections = $collections;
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

    /**
     * @phpstan-return Attribute[]|null
     */
    public function getAttributes(): ?array
    {
        return $this->attributes;
    }

    /**
     * @phpstan-param Attribute[]|null $attributes
     */
    public function setAttributes(?array $attributes): void
    {
        $this->attributes = $attributes;
    }

    public function getNameHighlight(): ?string
    {
        return $this->nameHighlight;
    }

    public function setNameHighlight(?string $nameHighlight): void
    {
        $this->nameHighlight = $nameHighlight;
    }

    #[Groups([
        Asset::GROUP_LIST,
        Asset::GROUP_STORY,
        WebhookSerializationInterface::DEFAULT_GROUP,
        Share::GROUP_READ,
        Share::GROUP_PUBLIC_READ,
        ResolveEntitiesOutput::GROUP_READ,
    ])]
    #[ApiProperty(deprecationReason: 'Use the name property instead')]
    #[\Deprecated(message: 'Use getName() instead')]
    public function getResolvedName(): ?string
    {
        return $this->name;
    }

    public function getGroupValue(): ?GroupValue
    {
        return $this->groupValue;
    }

    public function setGroupValue(?GroupValue $groupValue): void
    {
        $this->groupValue = $groupValue;
    }

    public function getSource(): ?AssetRendition
    {
        return $this->source;
    }

    public function setSource(?AssetRendition $source): void
    {
        $this->source = $source;
    }
}
