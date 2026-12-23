<?php

declare(strict_types=1);

namespace App\Entity\Core;

use Alchemy\AuthBundle\Security\JwtUser;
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
use App\Api\Model\Input\AttributeDefinitionInput;
use App\Api\Model\Output\AttributeDefinitionOutput;
use App\Api\Processor\DuplicateAttributeDefinitionProcessor;
use App\Api\Processor\InputMapperProcessor;
use App\Api\Processor\RevalidateAttributeDefinitionValuesProcessor;
use App\Api\Processor\Sort\AttributeDefinitionSortProcessor;
use App\Attribute\AttributeInterface;
use App\Attribute\Type\EntityAttributeType;
use App\Audit\AuditableInterface;
use App\Entity\Traits\AssetTypeTargetTrait;
use App\Entity\Traits\ErrorDisableInterface;
use App\Entity\Traits\ErrorDisableTrait;
use App\Entity\Traits\TranslationsTrait;
use App\Entity\Traits\WorkspaceTrait;
use App\Repository\Core\AttributeDefinitionRepository;
use App\Security\Voter\AbstractVoter;
use App\Validator\AttributeDefinitionLimitsConstraint;
use App\Validator\AttributeDefinitionQuotaConstraint;
use App\Validator\SameWorkspaceConstraint;
use App\Validator\TwigConstraint;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection as DoctrineCollection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[ApiResource(
    shortName: 'attribute-definition',
    operations: [
        new Get(
            security: 'is_granted("'.AbstractVoter::READ.'", object)',
        ),
        new Delete(security: 'is_granted("DELETE", object)'),
        new Patch(security: 'is_granted("'.AbstractVoter::EDIT.'", object)', processor: InputMapperProcessor::class),
        new Post(
            uriTemplate: '/attribute-definitions/{id}/duplicate',
            openapi: new OpenApiOperation(
                summary: 'Duplicate an attribute definition',
                description: 'Creates a copy of the definition in its workspace. The values of the assets are copied in the background on demand: the response then holds the ID of the operation task ("valuesCopyTaskId").',
                requestBody: new RequestBody(
                    content: new \ArrayObject([
                        'application/json' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'copyValues' => [
                                        'description' => 'Also copy the values and the suggestions of every asset',
                                        'type' => 'boolean',
                                        'default' => false,
                                    ],
                                ],
                            ],
                        ],
                    ]),
                    required: false,
                ),
            ),
            throwOnNotFound: true,
            security: 'is_granted("'.AbstractVoter::EDIT.'", object)',
            input: false,
            processor: DuplicateAttributeDefinitionProcessor::class,
            name: 'duplicate_attribute_definition',
        ),
        new Post(
            uriTemplate: '/attribute-definitions/{id}/revalidate-values',
            status: 202,
            openapi: new OpenApiOperation(
                summary: 'Check the existing values against the limits',
                description: 'Starts an operation task checking the values of every asset against the type and the limits of the definition ("minLength", "maxLength", "minValue", "maxValue"): the values out of them are flagged as invalid, the ones back within them no longer are. The task also reports the assets whose number of values is out of "minEntries" and "maxEntries". The response holds the ID of the task ("valuesRevalidationTaskId").',
                requestBody: new RequestBody(
                    content: new \ArrayObject([
                        'application/json' => ['schema' => ['type' => 'object']],
                    ]),
                    required: false,
                ),
            ),
            throwOnNotFound: true,
            security: 'is_granted("'.AbstractVoter::EDIT.'", object)',
            input: false,
            processor: RevalidateAttributeDefinitionValuesProcessor::class,
            name: 'revalidate_attribute_definition_values',
        ),
        new GetCollection(
            order: ['workspace' => 'ASC', 'position' => 'ASC', 'name' => 'ASC', 'id' => 'ASC'],
            normalizationContext: [
                'groups' => [AttributeDefinition::GROUP_LIST],
            ],
            parameters: [
                'searchable' => new QueryParameter(
                    filter: new ExactFilter(),
                    property: 'searchable',
                    schema: ['type' => 'boolean'],
                    castToArray: false,
                    castToNativeType: true,
                ),
                'facetEnabled' => new QueryParameter(
                    filter: new ExactFilter(),
                    property: 'facetEnabled',
                    schema: ['type' => 'boolean'],
                    castToArray: false,
                    castToNativeType: true,
                ),
                'translatable' => new QueryParameter(
                    filter: new ExactFilter(),
                    property: 'translatable',
                    schema: ['type' => 'boolean'],
                    castToArray: false,
                    castToNativeType: true,
                ),
                'multiple' => new QueryParameter(
                    filter: new ExactFilter(),
                    property: 'multiple',
                    schema: ['type' => 'boolean'],
                    castToArray: false,
                    castToNativeType: true,
                ),
                'enabled' => new QueryParameter(
                    filter: new ExactFilter(),
                    property: 'enabled',
                    schema: ['type' => 'boolean'],
                    castToArray: false,
                    castToNativeType: true,
                ),
                'sortable' => new QueryParameter(
                    filter: new ExactFilter(),
                    property: 'sortable',
                    schema: ['type' => 'boolean'],
                    castToArray: false,
                    castToNativeType: true,
                    hydra: false,
                ),
                'name' => new QueryParameter(
                    filter: new PartialSearchFilter(),
                    property: 'name',
                    schema: ['type' => 'string'],
                    castToArray: false,
                    hydra: false,
                ),
                'query' => new QueryParameter(
                    filter: new TranslatedTextSearchFilter(),
                    properties: ['name', 'slug'],
                    schema: ['type' => 'string'],
                    description: 'Contains match on the name, the slug or any translation of the name',
                    castToArray: false,
                    hydra: false,
                ),
                'ids' => new QueryParameter(
                    filter: InIdsFilter::class,
                    property: 'id',
                    hydra: false,
                ),
                'slugs' => new QueryParameter(
                    filter: new ExactFilter(),
                    property: 'slug',
                    schema: ['type' => 'array', 'items' => ['type' => 'string']],
                    hydra: false,
                ),
                'entityListId' => new QueryParameter(
                    filter: new ExactFilter(),
                    property: 'entityList',
                    schema: ['type' => 'string'],
                    castToArray: false,
                    hydra: false,
                ),
                'type' => new QueryParameter(
                    filter: new ExactFilter(),
                    property: 'type',
                    schema: ['type' => 'string'],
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
            ],
        ),
        new Post(
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            extraProperties: [InputMapperProcessor::ENTITY_SECURITY => 'is_granted("CREATE", object)'],
            processor: InputMapperProcessor::class,
        ),
        new Post(
            uriTemplate: '/attribute-definitions/sort',
            status: 200,
            processor: AttributeDefinitionSortProcessor::class,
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
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            input: false,
            output: false,
            name: 'put_sort',
        ),
    ],
    normalizationContext: [
        'groups' => [AttributeDefinition::GROUP_LIST, AttributeDefinition::GROUP_READ],
    ],
    input: AttributeDefinitionInput::class,
    output: AttributeDefinitionOutput::class,
    paginationClientItemsPerPage: true,
    paginationMaximumItemsPerPage: 1000,
)]
#[ORM\Table]
#[ORM\Index(columns: ['searchable'], name: 'searchable_idx')]
#[ORM\Index(columns: ['type'], name: 'type_idx')]
#[ORM\Index(columns: ['workspace_id', 'fill_from_name'], name: 'fill_from_name_idx')]
#[ORM\UniqueConstraint(name: 'uniq_attr_def_ws_name', columns: ['workspace_id', 'name'])]
#[ORM\UniqueConstraint(name: 'uniq_attr_def_ws_key', columns: ['workspace_id', 'key'])]
#[ORM\UniqueConstraint(name: 'uniq_attr_def_ws_slug', columns: ['workspace_id', 'slug'])]
#[ORM\ChangeTrackingPolicy('DEFERRED_EXPLICIT')]
#[ORM\Entity(repositoryClass: AttributeDefinitionRepository::class)]
#[SameWorkspaceConstraint(
    properties: [
        'workspace',
        'policy.workspace',
        'entityList.workspace',
    ],
)]
#[UniqueEntity(
    fields: ['workspace', 'name'],
    errorPath: 'name',
)]
#[AttributeDefinitionQuotaConstraint]
#[AttributeDefinitionLimitsConstraint]
class AttributeDefinition extends AbstractUuidEntity implements AuditableInterface, \Stringable, ErrorDisableInterface, LoggableChangeSetInterface
{
    use CreatedAtTrait;
    use UpdatedAtTrait;
    use WorkspaceTrait;
    use ErrorDisableTrait;
    use TranslationsTrait;
    use AssetTypeTargetTrait;
    final public const int OBJECT_INDEX = 14;

    final public const string GROUP_READ = 'attrdef:r';
    final public const string GROUP_LIST = 'attrdef:i';

    private const string OPT_EDITABLE_IN_GUI = 'gui-edit';
    private const string OPT_MIN_LENGTH = 'min-length';
    private const string OPT_MAX_LENGTH = 'max-length';
    private const string OPT_MIN_VALUE = 'min-value';
    private const string OPT_MAX_VALUE = 'max-value';
    private const string OPT_MIN_ENTRIES = 'min-entries';
    private const string OPT_MAX_ENTRIES = 'max-entries';
    private const string OPT_REQUIRED = 'req';
    private const string OPT_ANNOTATIONS = 'annotations';
    /**
     * Depths of the entity list hierarchy whose entities this attribute accepts (0: the entities without parent),
     * bounds included. A missing bound is open; both missing: any entity of the list (no hierarchy binding).
     */
    private const string OPT_HIERARCHY_DEPTH_MIN = 'hierarchy-depth-min';
    private const string OPT_HIERARCHY_DEPTH_MAX = 'hierarchy-depth-max';

    final public const string TR_FIELD_NAME = 'name';

    /**
     * Override trait for annotation.
     */
    #[ORM\ManyToOne(targetEntity: Workspace::class, inversedBy: 'attributeDefinitions')]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    protected ?Workspace $workspace = null;

    #[ORM\ManyToOne(targetEntity: AttributePolicy::class, inversedBy: 'definitions')]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    protected ?AttributePolicy $policy = null;

    /**
     * @var DoctrineCollection<int, Attribute>|null
     */
    #[ORM\OneToMany(mappedBy: 'definition', targetEntity: Attribute::class, cascade: ['remove'])]
    private ?DoctrineCollection $attributes = null;

    #[ORM\Column(type: Types::STRING, length: 100, nullable: false)]
    // Keep this group for ApiPlatform "assertMatchesResourceItemJsonSchema" test
    #[Groups([self::GROUP_READ, Asset::GROUP_READ, Asset::GROUP_LIST])]
    #[Assert\NotNull]
    #[Assert\NotBlank]
    private ?string $name = null;

    #[ORM\Column(type: Types::STRING, length: 100, nullable: true)]
    #[Gedmo\Slug(fields: ['name'], updatable: false, style: 'lower', unique: true, unique_base: 'workspace', separator: '')]
    private ?string $slug = null;

    /**
     * Apply this definition to files of this MIME type.
     * If null, applied to all files.
     */
    #[ORM\Column(type: Types::STRING, length: 100, nullable: true)]
    private ?string $fileType = null;

    #[ORM\Column(type: Types::STRING, length: 50, nullable: false)]
    #[Assert\NotNull]
    private ?string $type = null;

    #[ORM\ManyToOne(targetEntity: EntityList::class, inversedBy: 'definitions')]
    #[ORM\JoinColumn(nullable: true)]
    protected ?EntityList $entityList = null;

    #[ORM\Column(type: Types::BOOLEAN, nullable: false)]
    private bool $searchable = true;

    #[ORM\Column(type: Types::BOOLEAN, nullable: false)]
    private bool $facetEnabled = false;

    #[ORM\Column(type: Types::BOOLEAN, nullable: false)]
    private bool $sortable = false;

    #[ORM\Column(type: Types::BOOLEAN, nullable: false)]
    private bool $translatable = false;

    #[ORM\Column(type: Types::BOOLEAN, nullable: false)]
    private bool $multiple = false;

    #[ORM\Column(type: Types::BOOLEAN, nullable: false)]
    private bool $allowInvalid = false;

    #[ORM\Column(type: Types::BOOLEAN, nullable: false)]
    private bool $suggest = false;

    #[ORM\Column(type: Types::BOOLEAN, nullable: false)]
    private bool $editable = true;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $namePriority = null;

    /**
     * @var bool Whether this attribute should be set from the "name" property receive on POST /assets
     */
    #[ORM\Column(type: Types::BOOLEAN, nullable: false)]
    private bool $fillFromName = false;

    /**
     * Instructions given to the AI describer integration to fill this attribute.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Assert\Length(max: 4000)]
    private ?string $aiPrompt = null;

    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    private ?int $searchBoost = null;

    /**
     * Initialize attributes after asset creation from a Twig template; key=locale, value=Twig code.
     *
     * @var array<string, string|null>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    #[Assert\All([new TwigConstraint()])]
    private ?array $initialValues = null;

    /**
     * Ordered list of metadata tag names to read from the source file to initialize
     * the attribute. The first tag found in the file metadata is used.
     *
     * @var string[]|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $readFromMetadata = null;

    /**
     * List of metadata tag names into which the attribute value is written when the
     * asset (or its rendition) is exported.
     *
     * @var string[]|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $writeMetadata = null;

    /**
     * Restricts the renditions this attribute is written into. An empty collection means
     * every rendition whose definition has "writeMetadata" enabled.
     *
     * @var DoctrineCollection<int, RenditionDefinition>
     */
    #[ORM\ManyToMany(targetEntity: RenditionDefinition::class, inversedBy: 'writeMetadataAttributes')]
    #[ORM\JoinTable(name: 'attribute_definition_write_rendition')]
    private DoctrineCollection $writeMetadataRenditions;

    /**
     * Resolve this template (TWIG syntax) if no user value provided.
     *
     * @var array<string, string|null>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    #[Assert\All([new TwigConstraint()])]
    private ?array $fallback = null;

    /**
     * Unique key by workspace. Used to prevent duplicates.
     */
    #[ORM\Column(type: Types::STRING, length: 150, nullable: true)]
    private ?string $key = null;

    /**
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $labels = null;

    /**
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $options = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: false)]
    private int $position = 0;

    #[ORM\Column(type: Types::BOOLEAN, nullable: false, options: ['default' => true])]
    private bool $enabled = true;

    /**
     * Operation task copying the values of the original, on a definition just duplicated.
     */
    public ?string $valuesCopyTaskId = null;

    /**
     * Operation task checking the values of the assets against the limits, on a definition whose check was just asked.
     */
    public ?string $valuesRevalidationTaskId = null;

    public function __construct()
    {
        parent::__construct();

        $this->attributes = new ArrayCollection();
        $this->writeMetadataRenditions = new ArrayCollection();
    }

    /**
     * @return DoctrineCollection<int, Attribute>
     */
    public function getAttributes(): DoctrineCollection
    {
        return $this->attributes;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): void
    {
        $this->name = $name;
    }

    public function getFileType(): ?string
    {
        return $this->fileType;
    }

    public function setFileType(?string $fileType): void
    {
        $this->fileType = $fileType;
    }

    public function getType(): ?string
    {
        return $this->type;
    }

    public function setType(?string $type): void
    {
        $this->type = $type;
    }

    /**
     * @return array<string, string|null>|null
     */
    public function getFallback(): ?array
    {
        return $this->fallback;
    }

    /**
     * @param array<string, string|null>|null $fallback
     */
    public function setFallback(?array $fallback): void
    {
        $this->fallback = $fallback;
    }

    public function setFallbackEN(?string $fallback): void
    {
        $this->fallback['en'] = $fallback;
    }

    public function setFallbackFR(?string $fallback): void
    {
        $this->fallback['fr'] = $fallback;
    }

    public function setFallbackAll(?string $fallback): void
    {
        $this->fallback[AttributeInterface::NO_LOCALE] = $fallback;
    }

    public function getFallbackAll(): ?string
    {
        return $this->fallback[AttributeInterface::NO_LOCALE] ?? null;
    }

    public function getFallbackEN(): ?string
    {
        return $this->fallback['en'] ?? null;
    }

    public function getFallbackFR(): ?string
    {
        return $this->fallback['fr'] ?? null;
    }

    public function getSearchFieldName(): string
    {
        return $this->getId();
    }

    public function __toString(): string
    {
        if (null !== $name = $this->getName()) {
            return sprintf('%s (%s)', $name, $this->getWorkspace()->getName());
        }

        return $this->getId();
    }

    public function isSearchable(): bool
    {
        return $this->searchable;
    }

    public function setSearchable(bool $searchable): void
    {
        $this->searchable = $searchable;
    }

    public function isMultiple(): bool
    {
        return $this->multiple;
    }

    public function setMultiple(bool $multiple): void
    {
        $this->multiple = $multiple;
    }

    public function getSearchBoost(): ?int
    {
        return $this->searchBoost;
    }

    public function setSearchBoost(?int $searchBoost): void
    {
        $this->searchBoost = $searchBoost;
    }

    public function isTranslatable(): bool
    {
        return $this->translatable;
    }

    public function setTranslatable(bool $translatable): void
    {
        $this->translatable = $translatable;
    }

    public function isAllowInvalid(): bool
    {
        return $this->allowInvalid;
    }

    public function setAllowInvalid(bool $allowInvalid): void
    {
        $this->allowInvalid = $allowInvalid;
    }

    public function getKey(): ?string
    {
        return $this->key;
    }

    public function setKey(?string $key): void
    {
        $this->key = $key;
    }

    public function isFacetEnabled(): bool
    {
        return $this->facetEnabled;
    }

    public function setFacetEnabled(bool $facetEnabled): void
    {
        $this->facetEnabled = $facetEnabled;
    }

    public function getSlug(): ?string
    {
        return $this->slug;
    }

    public function setSlug(?string $slug): void
    {
        $this->slug = $slug;
    }

    public function getPolicy(): ?AttributePolicy
    {
        return $this->policy;
    }

    public function setPolicy(?AttributePolicy $policy): void
    {
        $this->policy = $policy;
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): void
    {
        $this->position = $position;
    }

    /**
     * @return array<string, string|null>|null
     */
    public function getInitialValues(): ?array
    {
        return $this->initialValues;
    }

    /**
     * @param array<string, string|null>|null $initialValues
     */
    public function setInitialValues(?array $initialValues): void
    {
        $this->initialValues = $initialValues;
        $this->normalizeInitialValues();
    }

    public function getInitialValuesAll(): ?string
    {
        return $this->initialValues[AttributeInterface::NO_LOCALE] ?? null;
    }

    public function setInitialValuesAll(?string $initializer): void
    {
        $this->initialValues[AttributeInterface::NO_LOCALE] = $initializer;
        $this->normalizeInitialValues();
    }

    private function normalizeInitialValues(): void
    {
        if (is_array($this->initialValues) && empty(array_filter($this->initialValues))) {
            $this->initialValues = null;
        }
    }

    /**
     * @return string[]|null
     */
    public function getReadFromMetadata(): ?array
    {
        return $this->readFromMetadata;
    }

    /**
     * @param string[]|null $readFromMetadata
     */
    public function setReadFromMetadata(?array $readFromMetadata): void
    {
        $this->readFromMetadata = self::normalizeMetadataList($readFromMetadata);
    }

    /**
     * @return string[]|null
     */
    public function getWriteMetadata(): ?array
    {
        return $this->writeMetadata;
    }

    /**
     * @param string[]|null $writeMetadata
     */
    public function setWriteMetadata(?array $writeMetadata): void
    {
        $this->writeMetadata = self::normalizeMetadataList($writeMetadata);
    }

    /**
     * @return DoctrineCollection<int, RenditionDefinition>
     */
    public function getWriteMetadataRenditions(): DoctrineCollection
    {
        return $this->writeMetadataRenditions;
    }

    /**
     * @param iterable<RenditionDefinition> $renditionDefinitions
     */
    public function setWriteMetadataRenditions(iterable $renditionDefinitions): void
    {
        $wanted = [];
        foreach ($renditionDefinitions as $renditionDefinition) {
            $wanted[$renditionDefinition->getId()] = $renditionDefinition;
        }

        // remove/add rather than clear/add: a cleared owning collection is scheduled for
        // deletion, and Doctrine then drops the inserts made in the same flush
        foreach ($this->writeMetadataRenditions->toArray() as $renditionDefinition) {
            if (!isset($wanted[$renditionDefinition->getId()])) {
                $this->writeMetadataRenditions->removeElement($renditionDefinition);
            }
        }

        foreach ($wanted as $renditionDefinition) {
            $this->addWriteMetadataRendition($renditionDefinition);
        }
    }

    public function addWriteMetadataRendition(RenditionDefinition $renditionDefinition): void
    {
        if (!$this->writeMetadataRenditions->contains($renditionDefinition)) {
            $this->writeMetadataRenditions->add($renditionDefinition);
        }
    }

    public function removeWriteMetadataRendition(RenditionDefinition $renditionDefinition): void
    {
        $this->writeMetadataRenditions->removeElement($renditionDefinition);
    }

    /**
     * Whether this attribute is written into the given rendition. A dynamic rendition has no
     * definition: only unscoped attributes reach it.
     */
    public function isWrittenIntoRendition(?RenditionDefinition $renditionDefinition): bool
    {
        if ($this->writeMetadataRenditions->isEmpty()) {
            return true;
        }

        return null !== $renditionDefinition && $this->writeMetadataRenditions->contains($renditionDefinition);
    }

    /**
     * @param string[]|null $list
     *
     * @return string[]|null
     */
    private static function normalizeMetadataList(?array $list): ?array
    {
        if (null === $list) {
            return null;
        }

        $list = array_values(array_filter(
            array_map('trim', $list),
            static fn (string $s): bool => '' !== $s,
        ));

        return [] === $list ? null : $list;
    }

    public function isSortable(): bool
    {
        return $this->sortable;
    }

    public function setSortable(bool $sortable): void
    {
        $this->sortable = $sortable;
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

    /**
     * @return array<string, mixed>|null
     */
    public function getOptions(): ?array
    {
        return $this->options;
    }

    /**
     * @param array<string, mixed>|null $options
     */
    public function setOptions(?array $options): void
    {
        $this->options = $options;
    }

    public function isSuggest(): bool
    {
        return $this->suggest;
    }

    public function setSuggest(bool $suggest): void
    {
        $this->suggest = $suggest;
    }

    public function getEntityHierarchyDepthMin(): ?int
    {
        return $this->options[self::OPT_HIERARCHY_DEPTH_MIN] ?? null;
    }

    public function setEntityHierarchyDepthMin(?int $entityHierarchyDepthMin): void
    {
        $this->setNumericOption(self::OPT_HIERARCHY_DEPTH_MIN, $entityHierarchyDepthMin);
    }

    public function getEntityHierarchyDepthMax(): ?int
    {
        return $this->options[self::OPT_HIERARCHY_DEPTH_MAX] ?? null;
    }

    public function setEntityHierarchyDepthMax(?int $entityHierarchyDepthMax): void
    {
        $this->setNumericOption(self::OPT_HIERARCHY_DEPTH_MAX, $entityHierarchyDepthMax);
    }

    /**
     * Options of a definition unbound from its list hierarchy.
     *
     * @param array<string, mixed>|null $options
     *
     * @return array<string, mixed>|null
     */
    public static function withoutHierarchyDepths(?array $options): ?array
    {
        unset($options[self::OPT_HIERARCHY_DEPTH_MIN], $options[self::OPT_HIERARCHY_DEPTH_MAX]);

        return empty($options) ? null : $options;
    }

    private function setNumericOption(string $key, int|float|null $value): void
    {
        if (null === $value) {
            unset($this->options[$key]);
        } else {
            $this->options[$key] = $value;
        }
    }

    /**
     * Whether an entity at this depth is accepted (always when the attribute is not bound to the hierarchy).
     */
    public function acceptsHierarchyDepth(int $depth): bool
    {
        $min = $this->getEntityHierarchyDepthMin();
        $max = $this->getEntityHierarchyDepthMax();

        return (null === $min || $depth >= $min) && (null === $max || $depth <= $max);
    }

    public function getEntityList(): ?EntityList
    {
        return $this->entityList;
    }

    public function setEntityList(?EntityList $entityList): void
    {
        $this->entityList = $entityList;
    }

    public function disableAfterErrors(): void
    {
        $this->setEnabled(false);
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

    public function setEditable(bool $editable): void
    {
        $this->editable = $editable;
    }

    public function isEditable(): bool
    {
        return $this->editable;
    }

    public function setEditableInGui(bool $editable): void
    {
        $this->options[self::OPT_EDITABLE_IN_GUI] = $editable;
    }

    public function isEditableInGui(): bool
    {
        return $this->options[self::OPT_EDITABLE_IN_GUI] ?? true;
    }

    /**
     * Length bounds (in characters, included) of a value, for the types supporting them
     * ({@see \App\Attribute\Type\AttributeTypeInterface::supportsLengthLimits()}).
     */
    public function setMaxLength(?int $maxLength): void
    {
        $this->setNumericOption(self::OPT_MAX_LENGTH, $maxLength);
    }

    public function getMaxLength(): ?int
    {
        return $this->options[self::OPT_MAX_LENGTH] ?? null;
    }

    public function setMinLength(?int $minLength): void
    {
        $this->setNumericOption(self::OPT_MIN_LENGTH, $minLength);
    }

    public function getMinLength(): ?int
    {
        return $this->options[self::OPT_MIN_LENGTH] ?? null;
    }

    /**
     * Bounds (included) of a numeric value, for the types supporting them
     * ({@see \App\Attribute\Type\AttributeTypeInterface::supportsValueLimits()}).
     */
    public function setMinValue(?float $minValue): void
    {
        $this->setNumericOption(self::OPT_MIN_VALUE, $minValue);
    }

    public function getMinValue(): ?float
    {
        return self::toFloat($this->options[self::OPT_MIN_VALUE] ?? null);
    }

    public function setMaxValue(?float $maxValue): void
    {
        $this->setNumericOption(self::OPT_MAX_VALUE, $maxValue);
    }

    public function getMaxValue(): ?float
    {
        return self::toFloat($this->options[self::OPT_MAX_VALUE] ?? null);
    }

    /**
     * Bounds (included) of the number of values of a multiple attribute, per locale.
     * A minimum of 1 or more makes the attribute mandatory.
     */
    public function setMinEntries(?int $minEntries): void
    {
        $this->setNumericOption(self::OPT_MIN_ENTRIES, $minEntries);
    }

    public function getMinEntries(): ?int
    {
        return $this->options[self::OPT_MIN_ENTRIES] ?? null;
    }

    public function setMaxEntries(?int $maxEntries): void
    {
        $this->setNumericOption(self::OPT_MAX_ENTRIES, $maxEntries);
    }

    public function getMaxEntries(): ?int
    {
        return $this->options[self::OPT_MAX_ENTRIES] ?? null;
    }

    public function hasValueLimits(): bool
    {
        return null !== $this->getMinLength() || null !== $this->getMaxLength()
            || null !== $this->getMinValue() || null !== $this->getMaxValue();
    }

    public function hasEntriesLimits(): bool
    {
        return $this->multiple && (null !== $this->getMinEntries() || null !== $this->getMaxEntries());
    }

    /**
     * JSON gives back 5 for 5.0.
     */
    private static function toFloat(mixed $value): ?float
    {
        return is_numeric($value) ? (float) $value : null;
    }

    public function isRequired(): bool
    {
        return $this->options[self::OPT_REQUIRED] ?? false;
    }

    /**
     * Whether the GUI lets users draw annotations on the asset for a value of this attribute.
     */
    public function isAnnotationsEnabled(): bool
    {
        return $this->options[self::OPT_ANNOTATIONS] ?? false;
    }

    public function setAnnotationsEnabled(bool $enabled): void
    {
        if (!$enabled) {
            unset($this->options[self::OPT_ANNOTATIONS]);

            return;
        }

        $this->options[self::OPT_ANNOTATIONS] = true;
    }

    public function setRequired(bool $required): void
    {
        if (!$required) {
            unset($this->options[self::OPT_REQUIRED]);

            return;
        }

        $this->options[self::OPT_REQUIRED] = true;
    }

    public function isUseAsName(): bool
    {
        return null !== $this->namePriority;
    }

    public function getNamePriority(): ?int
    {
        return $this->namePriority;
    }

    public function setNamePriority(?int $namePriority): void
    {
        $this->namePriority = $namePriority;
    }

    public function isFillFromName(): bool
    {
        return $this->fillFromName;
    }

    public function setFillFromName(bool $fillFromName): void
    {
        $this->fillFromName = $fillFromName;
    }

    public function getAiPrompt(): ?string
    {
        return $this->aiPrompt;
    }

    public function setAiPrompt(?string $aiPrompt): void
    {
        $aiPrompt = null !== $aiPrompt ? trim($aiPrompt) : null;
        $this->aiPrompt = '' === $aiPrompt ? null : $aiPrompt;
    }

    public function getOwnerId(): ?string
    {
        return $this->getWorkspace()?->getOwnerId();
    }

    #[Assert\Callback]
    public function validateOptionsConsistency(ExecutionContextInterface $context): void
    {
        if ($this->multiple && ($this->fillFromName || null !== $this->namePriority)) {
            $context->buildViolation('A multiple values attribute cannot be filled from or used as the asset name.')
                ->atPath($this->fillFromName ? 'fillFromName' : 'namePriority')
                ->addViolation();
        }

        if ($this->translatable && EntityAttributeType::NAME === $this->type) {
            $context->buildViolation('An entity attribute cannot be translatable: translations come from the entity list.')
                ->atPath('translatable')
                ->addViolation();
        }
    }

    #[Assert\Callback]
    public function validateHierarchyBinding(ExecutionContextInterface $context): void
    {
        $min = $this->getEntityHierarchyDepthMin();
        $max = $this->getEntityHierarchyDepthMax();
        if (null === $min && null === $max) {
            return;
        }

        $path = null !== $min ? 'entityHierarchyDepthMin' : 'entityHierarchyDepthMax';
        if (null === $this->entityList) {
            $context->buildViolation('A hierarchy depth needs an entity list.')
                ->atPath($path)
                ->addViolation();
        } elseif (!$this->entityList->isHierarchy()) {
            $context->buildViolation('A hierarchy depth needs an entity list flagged as a hierarchy.')
                ->atPath($path)
                ->addViolation();
        }

        if (null !== $min && null !== $max && $min > $max) {
            $context->buildViolation('The minimum hierarchy depth must not exceed the maximum one.')
                ->atPath('entityHierarchyDepthMin')
                ->addViolation();
        }
    }
}
