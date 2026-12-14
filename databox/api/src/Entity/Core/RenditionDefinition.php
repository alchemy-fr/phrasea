<?php

declare(strict_types=1);

namespace App\Entity\Core;

use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use Alchemy\CoreBundle\Entity\Traits\CreatedAtTrait;
use Alchemy\CoreBundle\Entity\Traits\UpdatedAtTrait;
use Alchemy\TrackBundle\LoggableChangeSetInterface;
use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\RequestBody;
use App\Api\Filter\AssetTypeTargetFilter;
use App\Api\Filter\InIdsFilter;
use App\Api\Filter\TranslatedTextSearchFilter;
use App\Api\Model\Input\RenditionDefinitionInput;
use App\Api\Model\Output\RenditionDefinitionOutput;
use App\Api\Processor\DuplicateRenditionDefinitionProcessor;
use App\Api\Processor\InputMapperProcessor;
use App\Api\Processor\Sort\RenditionDefinitionSortProcessor;
use App\Audit\AuditableInterface;
use App\Entity\Traits\AssetTypeTargetTrait;
use App\Entity\Traits\ErrorDisableInterface;
use App\Entity\Traits\ErrorDisableTrait;
use App\Entity\Traits\TranslationsTrait;
use App\Entity\Traits\WorkspaceTrait;
use App\Repository\Core\RenditionDefinitionRepository;
use App\Security\Voter\AbstractVoter;
use App\Validator as CustomAssert;
use App\Validator\SameWorkspaceConstraint;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection as DoctrineCollection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[ApiResource(
    shortName: 'rendition-definition',
    operations: [
        new Get(
            normalizationContext: [
                'groups' => [RenditionDefinition::GROUP_READ],
            ],
            security: 'is_granted("READ", object)'
        ),
        new Delete(security: 'is_granted("DELETE", object)'),
        new Patch(
            normalizationContext: [
                'groups' => [RenditionDefinition::GROUP_READ],
            ],
            security: 'is_granted("EDIT", object)',
            input: RenditionDefinitionInput::class,
            processor: InputMapperProcessor::class,
        ),
        new Post(
            uriTemplate: '/rendition-definitions/{id}/duplicate',
            normalizationContext: [
                'groups' => [RenditionDefinition::GROUP_READ],
            ],
            throwOnNotFound: true,
            security: 'is_granted("'.AbstractVoter::EDIT.'", object)',
            input: false,
            processor: DuplicateRenditionDefinitionProcessor::class,
            name: 'duplicate_rendition_definition',
        ),
        new GetCollection(
            parameters: [
                'name' => new QueryParameter(
                    filter: new PartialSearchFilter(),
                    property: 'name',
                    schema: ['type' => 'string'],
                    castToArray: false,
                    hydra: false,
                ),
                'query' => new QueryParameter(
                    filter: new TranslatedTextSearchFilter(),
                    properties: ['name'],
                    schema: ['type' => 'string'],
                    description: 'Contains match on the name or any translation of the name',
                    castToArray: false,
                    hydra: false,
                ),
                'workspaceId' => new QueryParameter(
                    filter: new ExactFilter(),
                    property: 'workspace',
                    schema: ['type' => 'string'],
                    castToArray: false,
                    hydra: false,
                ),
                'workspaceIds' => new QueryParameter(
                    filter: InIdsFilter::class,
                    property: 'workspace',
                ),
                'target' => new QueryParameter(
                    filter: AssetTypeTargetFilter::class,
                    property: 'target',
                ),
                'assetId' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Hides the definitions an asset policy hides for this asset (READ required on the asset)',
                    castToArray: false,
                    hydra: false,
                ),
                'assetIds' => new QueryParameter(
                    schema: ['type' => 'array<string>'],
                    description: 'Hides the definitions the asset policies hide on every one of these assets that belongs to their workspace (at most 100 assets, READ required on each)',
                    hydra: false,
                ),
            ],
        ),
        new Post(
            normalizationContext: [
                'groups' => [RenditionDefinition::GROUP_READ],
            ],
            extraProperties: [InputMapperProcessor::ENTITY_SECURITY => 'is_granted("CREATE", object)'],
            processor: InputMapperProcessor::class,
        ),
        new Post(
            uriTemplate: '/rendition-definitions/sort',
            status: 200,
            processor: RenditionDefinitionSortProcessor::class,
            openapi: new OpenApiOperation(
                summary: 'Reorder items',
                description: 'Reorder items',
                requestBody: new RequestBody(
                    content: new \ArrayObject([
                        'application/json' => [
                            'schema' => [
                                'description' => 'Ordered list of IDs',
                                'type' => 'array',
                                'items' => ['type' => 'string'],
                            ],
                        ],
                    ]),
                ),
            ),
            input: false,
            output: false,
            read: false,
            name: 'post_sort'
        ),
    ],
    normalizationContext: [
        'groups' => [RenditionDefinition::GROUP_LIST],
    ],
    denormalizationContext: [
        'groups' => [RenditionDefinition::GROUP_WRITE],
    ],
    input: RenditionDefinitionInput::class,
    output: RenditionDefinitionOutput::class,
    order: ['priority' => 'DESC', 'name' => 'ASC', 'id' => 'ASC'],
)]
#[ORM\Index(columns: ['workspace_id', 'name'], name: 'rend_def_ws_name')]
#[ORM\UniqueConstraint(name: 'uniq_rend_def_ws_key', columns: ['workspace_id', 'key'])]
#[ORM\Table]
#[ORM\Entity(repositoryClass: RenditionDefinitionRepository::class)]
#[SameWorkspaceConstraint(
    properties: ['workspace', 'policy.workspace', 'parent.workspace'],
)]
class RenditionDefinition extends AbstractUuidEntity implements AuditableInterface, LoggableChangeSetInterface, ErrorDisableInterface, \Stringable
{
    use CreatedAtTrait;
    use UpdatedAtTrait;
    use WorkspaceTrait;
    use TranslationsTrait;
    use AssetTypeTargetTrait;
    use ErrorDisableTrait;
    final public const int OBJECT_INDEX = 16;

    final public const int BUILD_MODE_NONE = 0;
    final public const int BUILD_MODE_PICK_SOURCE = 1;
    final public const int BUILD_MODE_CUSTOM = 2;
    final public const array BUILT_IN_RENDITIONS = [
        'source',
        'main',
        'preview',
        'thumbnail',
        'animatedThumbnail',
    ];

    public const array BUILD_MODE_CHOICES = [
        'None' => RenditionDefinition::BUILD_MODE_NONE,
        'Pick source file' => RenditionDefinition::BUILD_MODE_PICK_SOURCE,
        'Custom' => RenditionDefinition::BUILD_MODE_CUSTOM,
    ];

    final public const string GROUP_READ = 'renddef:r';
    final public const string GROUP_LIST = 'renddef:i';
    final public const string GROUP_WRITE = 'renddef:w';

    /**
     * Config key: whether the asset attribute values (attribute definitions "writeMetadata")
     * should be embedded into the rendition file on export.
     */
    final public const string CONFIG_WRITE_METADATA = 'write_metadata';

    /**
     * Config key: hardcoded metadata (tag group id => value) written into the exported rendition file.
     */
    final public const string CONFIG_METADATA = 'metadata';

    final public const string TR_FIELD_NAME = 'name';

    /**
     * Override trait for annotation.
     */
    #[ORM\ManyToOne(targetEntity: Workspace::class, inversedBy: 'renditionDefinitions')]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    protected ?Workspace $workspace = null;

    #[ORM\ManyToOne(targetEntity: self::class)]
    #[ORM\JoinColumn(nullable: true)]
    protected ?self $parent = null;

    /**
     * Unique key by workspace. Used to prevent duplicates.
     */
    #[ORM\Column(type: Types::STRING, length: 150, nullable: true)]
    private ?string $key = null;

    #[ORM\Column(type: Types::STRING, length: 80)]
    #[Assert\NotNull]
    private ?string $name = null;

    #[ORM\ManyToOne(targetEntity: RenditionPolicy::class, inversedBy: 'definitions')]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    protected ?RenditionPolicy $policy = null;

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $download = true;

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $substitutable = true;

    /**
     * Arbitrary configuration for the rendition definition (e.g. metadata).
     *
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $config = null;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $buildMode = self::BUILD_MODE_NONE;

    /**
     * Given as the source of the assets: its policy decides who gets their source file.
     */
    #[ORM\Column(type: Types::BOOLEAN, nullable: false, options: ['default' => false])]
    private bool $useAsSource = false;

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $useAsMain = false;

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $useAsPreview = false;

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $useAsThumbnail = false;

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $useAsAnimatedThumbnail = false;

    /**
     * Built by the workers before the other renditions (their heavy jobs go to the high priority queue).
     */
    #[ORM\Column(type: Types::BOOLEAN, nullable: false, options: ['default' => false])]
    private bool $buildFirst = false;

    /**
     * Turned off after repeated build errors: the definition is no longer built until it is enabled again.
     */
    #[ORM\Column(type: Types::BOOLEAN, nullable: false, options: ['default' => true])]
    private bool $enabled = true;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[CustomAssert\ValidRenditionDefinitionConstraint]
    private ?string $definition = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: false)]
    #[Assert\NotNull]
    private int $priority = 0;

    /**
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $labels = null;

    /**
     * @var DoctrineCollection<int, AssetRendition>|null
     */
    #[ORM\OneToMany(mappedBy: 'definition', targetEntity: AssetRendition::class, cascade: ['remove'])]
    protected ?DoctrineCollection $renditions = null;

    /**
     * The attribute definitions explicitly scoped to this rendition (inverse side).
     *
     * @var DoctrineCollection<int, AttributeDefinition>
     */
    #[ORM\ManyToMany(targetEntity: AttributeDefinition::class, mappedBy: 'writeMetadataRenditions')]
    private DoctrineCollection $writeMetadataAttributes;

    public function __construct()
    {
        parent::__construct();

        $this->renditions = new ArrayCollection();
        $this->writeMetadataAttributes = new ArrayCollection();
    }

    /**
     * @return DoctrineCollection<int, AttributeDefinition>
     */
    public function getWriteMetadataAttributes(): DoctrineCollection
    {
        return $this->writeMetadataAttributes;
    }

    /**
     * @param iterable<AttributeDefinition> $attributeDefinitions
     */
    public function setWriteMetadataAttributes(iterable $attributeDefinitions): void
    {
        $wanted = [];
        foreach ($attributeDefinitions as $attributeDefinition) {
            $wanted[$attributeDefinition->getId()] = $attributeDefinition;
        }

        // the owning side is AttributeDefinition: drive it, and keep the inverse in sync
        foreach ($this->writeMetadataAttributes->toArray() as $attributeDefinition) {
            if (!isset($wanted[$attributeDefinition->getId()])) {
                $attributeDefinition->removeWriteMetadataRendition($this);
                $this->writeMetadataAttributes->removeElement($attributeDefinition);
            }
        }

        foreach ($wanted as $attributeDefinition) {
            $attributeDefinition->addWriteMetadataRendition($this);
            if (!$this->writeMetadataAttributes->contains($attributeDefinition)) {
                $this->writeMetadataAttributes->add($attributeDefinition);
            }
        }
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    public function isUseAsSource(): bool
    {
        return $this->useAsSource;
    }

    public function setUseAsSource(bool $useAsSource): void
    {
        $this->useAsSource = $useAsSource;
    }

    /**
     * Only the definition picking the source file itself carries the very source file.
     */
    #[Assert\Callback]
    public function validateUseAsSource(ExecutionContextInterface $context): void
    {
        if (!$this->useAsSource) {
            return;
        }

        if (self::BUILD_MODE_PICK_SOURCE !== $this->buildMode || null !== $this->parent) {
            $context->buildViolation('Only a definition picking the source file, without parent, can be used as source.')
                ->atPath('useAsSource')
                ->addViolation();
        }
    }

    public function isUseAsMain(): bool
    {
        return $this->useAsMain;
    }

    public function setUseAsMain(bool $useAsMain): void
    {
        $this->useAsMain = $useAsMain;
    }

    public function isUseAsPreview(): bool
    {
        return $this->useAsPreview;
    }

    public function setUseAsPreview(bool $useAsPreview): void
    {
        $this->useAsPreview = $useAsPreview;
    }

    public function isUseAsThumbnail(): bool
    {
        return $this->useAsThumbnail;
    }

    public function setUseAsThumbnail(bool $useAsThumbnail): void
    {
        $this->useAsThumbnail = $useAsThumbnail;
    }

    public function isUseAsAnimatedThumbnail(): bool
    {
        return $this->useAsAnimatedThumbnail;
    }

    public function setUseAsAnimatedThumbnail(bool $useAsAnimatedThumbnail): void
    {
        $this->useAsAnimatedThumbnail = $useAsAnimatedThumbnail;
    }

    public function isBuildFirst(): bool
    {
        return $this->buildFirst;
    }

    public function setBuildFirst(bool $buildFirst): void
    {
        $this->buildFirst = $buildFirst;
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): void
    {
        if (!$this->enabled && $enabled) {
            $this->clearErrors();
        }

        $this->enabled = $enabled;
    }

    public function disableAfterErrors(): void
    {
        $this->setEnabled(false);
    }

    public function getOwnerId(): ?string
    {
        return $this->getWorkspace()?->getOwnerId();
    }

    public function getDefinition(): ?string
    {
        return $this->definition;
    }

    public function setDefinition(?string $definition): void
    {
        $this->definition = $definition;
    }

    public function getPolicy(): ?RenditionPolicy
    {
        return $this->policy;
    }

    public function setPolicy(?RenditionPolicy $policy): void
    {
        $this->policy = $policy;
    }

    public function getPriority(): int
    {
        return $this->priority;
    }

    public function setPriority(int $priority): void
    {
        $this->priority = $priority;
    }

    public function __toString(): string
    {
        return sprintf('%s (%s)', $this->getName(), $this->getWorkspace()->getName());
    }

    public function isDownload(): bool
    {
        return $this->download;
    }

    public function setDownload(bool $download): void
    {
        $this->download = $download;
    }

    public function getBuildMode(): int
    {
        return $this->buildMode;
    }

    public function setBuildMode(int $buildMode): void
    {
        $this->buildMode = $buildMode;
    }

    public function getKey(): ?string
    {
        return $this->key;
    }

    public function setKey(?string $key): void
    {
        $this->key = $key;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getLabels(): ?array
    {
        return $this->labels;
    }

    /**
     * @param array<string, mixed>|null $labels
     */
    public function setLabels(?array $labels): void
    {
        $this->labels = $labels;
    }

    public function isSubstitutable(): bool
    {
        return $this->substitutable;
    }

    public function setSubstitutable(bool $substitutable): void
    {
        $this->substitutable = $substitutable;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getConfig(): ?array
    {
        return $this->config;
    }

    /**
     * @param array<string, mixed>|null $config
     */
    public function setConfig(?array $config): void
    {
        $this->config = $config;
    }

    public function isWriteMetadata(): bool
    {
        return $this->config[self::CONFIG_WRITE_METADATA] ?? false;
    }

    public function setWriteMetadata(bool $writeMetadata): void
    {
        $this->config[self::CONFIG_WRITE_METADATA] = $writeMetadata;
    }

    /**
     * @return array<string, string> Map of metadata tag group id (e.g. "IPTC:CopyrightNotice") to hardcoded value
     */
    #[CustomAssert\ValidRenditionMetadataConstraint]
    public function getMetadata(): array
    {
        return $this->config[self::CONFIG_METADATA] ?? [];
    }

    /**
     * @param array<string, string>|null $metadata
     */
    public function setMetadata(?array $metadata): void
    {
        if (empty($metadata)) {
            unset($this->config[self::CONFIG_METADATA]);

            return;
        }

        $this->config[self::CONFIG_METADATA] = $metadata;
    }

    public function getParent(): ?self
    {
        return $this->parent;
    }

    public function setParent(?self $parent): void
    {
        if ($parent === $this) {
            throw new \InvalidArgumentException('Parent cannot be the same as the definition');
        }

        $this->parent = $parent;
    }
}
