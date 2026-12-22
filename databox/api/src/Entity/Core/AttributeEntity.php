<?php

declare(strict_types=1);

namespace App\Entity\Core;

use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use Alchemy\CoreBundle\Entity\Traits\CreatedAtTrait;
use Alchemy\CoreBundle\Entity\Traits\UpdatedAtTrait;
use Alchemy\CoreBundle\Util\LocaleUtil;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter as OrmPartialSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter as OrmSortFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use App\Api\Filter\ExactSearchFilter;
use App\Api\Filter\Hierarchy\EntityBranchFilter;
use App\Api\Filter\Hierarchy\EntityDefinitionFilter;
use App\Api\Filter\Hierarchy\EntityParentFilter;
use App\Api\Filter\Hierarchy\EntityPlaceholderFilter;
use App\Api\Filter\InIdsFilter;
use App\Api\Filter\PartialSearchFilter;
use App\Api\Filter\SortFilter;
use App\Api\Model\Input\MergeAttributeEntitiesInput;
use App\Api\Model\Output\EntityHierarchyImpactOutput;
use App\Api\Model\Output\ResolveEntitiesOutput;
use App\Api\Processor\AddAttributeEntityProcessor;
use App\Api\Processor\AttributeEntityHierarchyProcessor;
use App\Api\Processor\DeleteAttributeEntityImageProcessor;
use App\Api\Processor\DeleteAttributeEntityProcessor;
use App\Api\Processor\MergeAttributeEntitiesProcessor;
use App\Api\Processor\UploadAttributeEntityImageProcessor;
use App\Api\Provider\AttributeEntityCollectionProvider;
use App\Api\Provider\EntityHierarchyImpactProvider;
use App\Attribute\IndexableLocales;
use App\Audit\AuditableInterface;
use App\Elasticsearch\Filter\ElasticsearchFilterInterface;
use App\Elasticsearch\Filter\SuggestQueryFilter;
use App\Entity\Traits\WorkspaceTrait;
use App\Repository\Core\AttributeEntityRepository;
use App\Security\IntegrationAuthenticator;
use App\Security\Voter\EntityListVoter;
use App\Validator\SameWorkspaceConstraint;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Doctrine\ORM\Mapping\UniqueConstraint;
use Ramsey\Uuid\UuidInterface;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[ApiResource(
    shortName: 'attribute-entity',
    operations: [
        new Get(security: 'is_granted("READ", object)'),
        new Delete(
            security: 'is_granted("DELETE", object)',
            processor: DeleteAttributeEntityProcessor::class,
        ),
        // Moving a value to another list takes the edition of both lists
        new Patch(
            security: 'is_granted("EDIT", object)',
            securityPostDenormalize: self::LIST_CHANGE_SECURITY,
            processor: AttributeEntityHierarchyProcessor::class,
        ),
        // EDIT on the entity, checked by the provider
        new Get(
            uriTemplate: '/attribute-entities/{id}/hierarchy-impact',
            normalizationContext: [
                'groups' => [
                    EntityHierarchyImpactOutput::GROUP_READ,
                ],
            ],
            output: EntityHierarchyImpactOutput::class,
            name: 'hierarchy_impact',
            provider: EntityHierarchyImpactProvider::class,
        ),
        new GetCollection(
            normalizationContext: [
                'groups' => [
                    self::GROUP_LIST,
                ],
            ],
            // The Uploader reads the approved values of the lists of its integration for the forms filled through an upload link
            extraProperties: [IntegrationAuthenticator::OPERATION_ACCESS => true],
            parameters: [
                'workspace' => new QueryParameter(
                    filter: ExactSearchFilter::class,
                    property: 'workspace',
                    extraProperties: [ElasticsearchFilterInterface::ES_FIELD => 'workspaceId'],
                ),
                'workspace[]' => new QueryParameter(property: 'workspace', openApi: false),
                'list' => new QueryParameter(
                    filter: ExactSearchFilter::class,
                    property: 'list',
                    extraProperties: [ElasticsearchFilterInterface::ES_FIELD => 'listId'],
                ),
                'list[]' => new QueryParameter(property: 'list', openApi: false),
                'ids' => new QueryParameter(
                    filter: InIdsFilter::class,
                    property: 'id',
                    extraProperties: [ElasticsearchFilterInterface::ES_FIELD => 'id'],
                    hydra: false,
                ),
                'value' => new QueryParameter(
                    filter: new PartialSearchFilter(),
                    property: 'value',
                    schema: ['type' => 'string'],
                    extraProperties: [ElasticsearchFilterInterface::ES_FIELD => 'value.raw'],
                    castToArray: false,
                ),
                'status' => new QueryParameter(
                    filter: ExactSearchFilter::class,
                    property: 'status',
                    schema: ['type' => 'integer'],
                    description: 'Approved (0), pending (1) or rejected (2) values only, one value or a list (status[]=0&status[]=1); ignored on a "query" search',
                    castToArray: false,
                ),
                'status[]' => new QueryParameter(property: 'status', openApi: false),
                'note' => new QueryParameter(
                    filter: new OrmPartialSearchFilter(),
                    property: 'note',
                    schema: ['type' => 'string'],
                    description: 'Contains match on the note (ignored on a "query" search)',
                    castToArray: false,
                ),
                'usage' => new QueryParameter(
                    schema: ['type' => 'boolean'],
                    description: 'Also counts the attribute values referencing each entity ("usage")',
                    castToArray: false,
                ),
                'query' => new QueryParameter(
                    filter: new SuggestQueryFilter(),
                    schema: ['type' => 'string'],
                    description: 'Search-as-you-type on the value (switches the search to Elasticsearch)',
                    extraProperties: [ElasticsearchFilterInterface::ES_FIELD => 'value'],
                    castToArray: false,
                ),
                // The sorts apply in the order declared here, whatever the order of the query string: position first,
                // the value telling apart the siblings of equal position (never moved). position is not indexed: ORM only.
                'order[position]' => new QueryParameter(filter: new OrmSortFilter(), property: 'position', castToArray: false),
                'order[value]' => new QueryParameter(
                    filter: new SortFilter(),
                    property: 'value',
                    extraProperties: [ElasticsearchFilterInterface::ES_FIELD => 'value.raw'],
                    castToArray: false,
                ),
                // createdAt, updatedAt, status and note are not indexed: ORM only (ignored on a "query" search)
                'order[createdAt]' => new QueryParameter(filter: new OrmSortFilter(), property: 'createdAt', castToArray: false),
                'order[updatedAt]' => new QueryParameter(filter: new OrmSortFilter(), property: 'updatedAt', castToArray: false),
                'order[status]' => new QueryParameter(filter: new OrmSortFilter(), property: 'status', castToArray: false),
                'order[note]' => new QueryParameter(filter: new OrmSortFilter(), property: 'note', castToArray: false),
                'order[hierarchy]' => new QueryParameter(
                    schema: ['type' => 'string', 'enum' => ['asc']],
                    description: 'On a "query" search only: the matches in the order of the hierarchy (each entity before its children, the siblings in their order), up to the first 10000',
                    castToArray: false,
                ),
                'parent' => new QueryParameter(
                    filter: new EntityParentFilter(),
                    schema: ['type' => 'string'],
                    description: 'Direct children of this entity (ID), ordered by position',
                    castToArray: false,
                ),
                'depth' => new QueryParameter(
                    filter: ExactSearchFilter::class,
                    property: 'hierarchyDepth',
                    schema: ['type' => 'integer'],
                    description: 'Entities at this depth of the list hierarchy (0: the entities without parent)',
                    extraProperties: [ElasticsearchFilterInterface::ES_FIELD => 'depth'],
                    castToArray: false,
                    castToNativeType: true,
                ),
                'branch' => new QueryParameter(
                    filter: new EntityBranchFilter(),
                    schema: ['type' => 'string'],
                    description: 'Descendants of this entity (ID)',
                    castToArray: false,
                ),
                'placeholder' => new QueryParameter(
                    filter: new EntityPlaceholderFilter(),
                    schema: ['type' => 'boolean'],
                    description: 'Hierarchy placeholders (empty levels) only (true) or excluded (false)',
                    castToArray: false,
                    castToNativeType: true,
                ),
                'definition' => new QueryParameter(
                    filter: EntityDefinitionFilter::class,
                    schema: ['type' => 'string'],
                    description: 'Entities accepted by this attribute definition (ID): its hierarchy depths when it is bound to them',
                    castToArray: false,
                ),
                'limit' => new QueryParameter(
                    schema: ['type' => 'integer'],
                    description: 'Page size (max 50 on a "query" search)',
                    castToArray: false,
                ),
                'page' => new QueryParameter(
                    schema: ['type' => 'integer'],
                    castToArray: false,
                ),
            ],
        ),
        new Post(
            securityPostDenormalize: 'is_granted("CREATE", object)',
            processor: AddAttributeEntityProcessor::class,
            parameters: [
                'reuse' => new QueryParameter(
                    schema: ['type' => 'boolean'],
                    description: 'Answer the value already at that level of the list (same value, parent and note) instead of adding another one; refused (422) when it was rejected',
                    castToNativeType: true,
                    castToArray: false,
                ),
            ],
        ),
        new Put(
            uriTemplate: '/attribute-entities/{id}/merge',
            input: MergeAttributeEntitiesInput::class,
            name: 'entities_merge',
            processor: MergeAttributeEntitiesProcessor::class,
        ),
        new Post(
            uriTemplate: '/attribute-entities/{id}/image',
            security: 'is_granted("EDIT", object)',
            input: false,
            throwOnNotFound: true,
            processor: UploadAttributeEntityImageProcessor::class,
            name: 'upload_image',
        ),
        new Delete(
            uriTemplate: '/attribute-entities/{id}/image',
            security: 'is_granted("EDIT", object)',
            processor: DeleteAttributeEntityImageProcessor::class,
            name: 'delete_image',
        ),
    ],
    normalizationContext: [
        'groups' => [
            self::GROUP_READ,
            self::GROUP_LIST,
        ],
    ],
    provider: AttributeEntityCollectionProvider::class,
)]

#[ORM\Entity(repositoryClass: AttributeEntityRepository::class)]
#[ORM\Index(columns: ['list_id'], name: 'entity_list_idx')]
#[ORM\Index(columns: ['list_id', 'parent_id', 'position'], name: 'entity_parent_idx')]
#[ORM\Index(columns: ['list_id', 'hierarchy_depth'], name: 'entity_depth_idx')]
#[ORM\Index(columns: ['created_at', 'id'], name: 'attribute_entity_created_at_id_idx')]
#[SameWorkspaceConstraint(
    properties: ['workspace', 'list.workspace'],
)]
#[UniqueConstraint(name: 'list_external_id_uniq', fields: ['list', 'externalId'])]
#[UniqueEntity(fields: ['list', 'externalId'], message: 'This external ID already exists in the list', errorPath: 'externalId')]
class AttributeEntity extends AbstractUuidEntity implements AuditableInterface, \Stringable
{
    use CreatedAtTrait;
    use UpdatedAtTrait;
    use WorkspaceTrait;

    final public const int OBJECT_INDEX = 25;

    final public const string GROUP_READ = 'attr-ent:r';
    final public const string GROUP_LIST = 'attr-ent:i';
    private const string LIST_CHANGE_SECURITY = 'object.getListId() == previous_object.getListId() or (is_granted("'.EntityListVoter::EDIT_VALUES.'", previous_object.getList()) and is_granted("'.EntityListVoter::EDIT_VALUES.'", object.getList()))';

    final public const int STATUS_APPROVED = 0;
    final public const int STATUS_PENDING = 1;
    final public const int STATUS_REJECTED = 2;

    private const string DATA_EMOJI = 'e';
    private const string DATA_COLOR = 'c';

    public const array STATUS_CHOICES = [
        'Approved' => self::STATUS_APPROVED,
        'Pending' => self::STATUS_PENDING,
        'Rejected' => self::STATUS_REJECTED,
    ];

    #[ORM\ManyToOne(targetEntity: EntityList::class, inversedBy: 'entities')]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    private ?EntityList $list = null;

    #[ORM\Column(type: Types::TEXT, nullable: false)]
    #[Groups([
        self::GROUP_LIST,
        ResolveEntitiesOutput::GROUP_READ,
        Asset::GROUP_LIST,
    ])]
    #[Assert\NotBlank(normalizer: 'trim')]
    private ?string $value = null;

    /**
     * @var array<string, list<string>>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    #[Groups([
        self::GROUP_LIST,
    ])]
    #[Assert\Type('array')]
    #[Assert\All([
        new Assert\Type('array'),
        new Assert\All([
            new Assert\Type('string'),
            new Assert\NotBlank(),
            new Assert\Length(max: 100),
        ]),
    ])]
    private ?array $synonyms = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $externalId = null;

    /**
     * Free text telling apart the values sharing the same name (homonyms).
     */
    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    #[Groups([
        self::GROUP_LIST,
        ResolveEntitiesOutput::GROUP_READ,
        Asset::GROUP_LIST,
    ])]
    #[Assert\Length(max: 255)]
    private ?string $note = null;

    /**
     * Number of attribute values referencing the entity on the assets the user can read, counted
     * on demand in the asset index by the collection provider ("usage" parameter):
     * {attributes: int, humanAttributes: int}.
     *
     * @var array{attributes: int, humanAttributes: int}|null
     */
    #[Groups([self::GROUP_LIST])]
    #[ApiProperty(writable: false)]
    private ?array $usage = null;

    /**
     * Order among the siblings of the hierarchy.
     */
    #[ORM\Column(type: Types::INTEGER, nullable: false)]
    #[Groups([self::GROUP_LIST])]
    private int $position = 0;

    /**
     * Parent in the list hierarchy; null at the top level (depth 0).
     * Moved by AttributeEntityHierarchyProcessor (EntityHierarchyManager).
     */
    #[ORM\ManyToOne(targetEntity: self::class, inversedBy: 'children')]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?self $parent = null;

    /**
     * @var Collection<int, self>
     */
    #[ORM\OneToMany(mappedBy: 'parent', targetEntity: self::class)]
    #[ORM\OrderBy(['position' => 'ASC'])]
    private Collection $children;

    /**
     * Absolute depth in the list hierarchy (0: no parent).
     * Maintained by EntityHierarchyManager, never written from the input.
     */
    #[ORM\Column(type: Types::INTEGER, nullable: false, options: ['default' => 0])]
    #[Groups([self::GROUP_LIST])]
    #[ApiProperty(writable: false)]
    private int $hierarchyDepth = 0;

    /**
     * Fills an empty level of the hierarchy (e.g. no district between a city and its streets):
     * never proposed nor written in an attribute.
     */
    #[ORM\Column(type: Types::BOOLEAN, nullable: false, options: ['default' => false])]
    #[Groups([self::GROUP_LIST])]
    private bool $placeholder = false;

    /**
     * Number of direct children, computed on read by the collection provider.
     */
    #[Groups([self::GROUP_LIST])]
    #[ApiProperty(writable: false)]
    private ?int $childCount = null;

    /**
     * Only the list moderators (its editors) change the status: a change by anyone else is reverted.
     */
    #[ORM\Column(type: Types::SMALLINT, nullable: false)]
    #[Groups([
        self::GROUP_LIST,
    ])]
    #[ApiProperty(securityPostDenormalize: 'is_granted("'.EntityListVoter::EDIT_VALUES.'", object.getList())')]
    private int $status = self::STATUS_APPROVED;

    /**
     * @var array<string, string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $data = null;

    /**
     * Exposed as "image" and "thumbnail" URLs by AttributeEntityNormalizer.
     */
    #[ORM\OneToOne(targetEntity: ImageSet::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    #[ApiProperty(writable: false)]
    private ?ImageSet $image = null;

    /**
     * @var array<string, string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    #[Groups([
        self::GROUP_LIST,
        ResolveEntitiesOutput::GROUP_READ,
        Asset::GROUP_LIST,
    ])]
    private ?array $translations = null;

    /**
     * Set on creation (AddAttributeEntityProcessor), never from the input.
     */
    #[ORM\Column(type: Types::STRING, length: 36, nullable: true)]
    #[ApiProperty(writable: false)]
    protected ?string $creatorId = null;

    public function __construct(string|UuidInterface|null $id = null)
    {
        parent::__construct($id);
        $this->children = new ArrayCollection();
    }

    public function getValue(): ?string
    {
        return $this->value;
    }

    public function setValue(?string $value): void
    {
        $this->value = $value;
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
     * @return array<string, string>|null
     */
    public function getTranslations(): ?array
    {
        return $this->translations;
    }

    /**
     * Used by ES.
     *
     * @return list<string>
     */
    public function getTranslatedValues(): array
    {
        return array_values(array_unique($this->translations ?? []));
    }

    /**
     * @param array<string, string>|null $translations
     */
    public function setTranslations(?array $translations): void
    {
        if (null !== $translations) {
            foreach ($translations as $locale => $v) {
                if (is_numeric($locale) || empty($v)) {
                    unset($translations[$locale]);
                } elseif (LocaleUtil::normalizeLocale($locale) !== $locale) {
                    $translations[LocaleUtil::normalizeLocale($locale)] = $v;
                    unset($translations[$locale]);
                }
            }
        }

        $this->translations = $translations;
    }

    public function getList(): ?EntityList
    {
        return $this->list;
    }

    /**
     * Used by ES.
     */
    public function getListId(): ?string
    {
        return $this->list?->getId();
    }

    public function setList(?EntityList $list): void
    {
        if (null !== $list && null === $this->workspace) {
            $this->setWorkspace($list->getWorkspace());
        }

        $this->list = $list;
    }

    /**
     * @return array<string, list<string>>|null
     */
    public function getSynonyms(): ?array
    {
        if (empty($this->synonyms)) {
            return null;
        }

        return $this->synonyms;
    }

    /**
     * @param array<mixed>|null $synonyms the lists indexed by locale, the other keys left out
     */
    public function setSynonyms(?array $synonyms): void
    {
        if (null !== $synonyms) {
            foreach ($synonyms as $locale => $lSynonyms) {
                if (is_array($lSynonyms)) {
                    $lSynonyms = self::normalizeSynonymList($lSynonyms);
                    $synonyms[$locale] = $lSynonyms;
                }
                if (is_numeric($locale) || empty($lSynonyms)) {
                    unset($synonyms[$locale]);
                } elseif (LocaleUtil::normalizeLocale($locale) !== $locale) {
                    $synonyms[LocaleUtil::normalizeLocale($locale)] = $lSynonyms;
                    unset($synonyms[$locale]);
                }
            }
        }

        $this->synonyms = $synonyms;
    }

    /**
     * The translation and synonym keys become fields of the asset index mapping, shared by every
     * workspace (see EntityAttributeType::normalizeElasticsearchValue()): only the indexable
     * locales are accepted, "_" being allowed for the synonyms only (merged values land there).
     */
    #[Assert\Callback]
    public function validateLocales(ExecutionContextInterface $context): void
    {
        $workspaceLocales = $this->getWorkspaceLocales();

        foreach (array_keys($this->translations ?? []) as $locale) {
            if (!IndexableLocales::isKnown((string) $locale, $workspaceLocales)) {
                $context->buildViolation('Unsupported locale "{{ locale }}".')
                    ->setParameter('{{ locale }}', (string) $locale)
                    ->atPath('translations')
                    ->addViolation();
            }
        }

        foreach (array_keys($this->synonyms ?? []) as $locale) {
            if (!IndexableLocales::isIndexable((string) $locale, $workspaceLocales)) {
                $context->buildViolation('Unsupported locale "{{ locale }}".')
                    ->setParameter('{{ locale }}', (string) $locale)
                    ->atPath('synonyms')
                    ->addViolation();
            }
        }
    }

    /**
     * @return string[]
     */
    public function getWorkspaceLocales(): array
    {
        return ($this->workspace ?? $this->list?->getWorkspace())?->getEnabledLocales() ?? [];
    }

    /**
     * Trimmed, without empty entries nor duplicates, and re-indexed: a list with gaps in its
     * keys would be stored as a JSON object.
     *
     * Entries other than strings are kept for the validation to reject them.
     *
     * @param array<mixed> $synonyms
     *
     * @return list<mixed>
     */
    private static function normalizeSynonymList(array $synonyms): array
    {
        $list = [];
        foreach ($synonyms as $synonym) {
            if (is_string($synonym)) {
                $synonym = trim($synonym);
                if ('' === $synonym || in_array($synonym, $list, true)) {
                    continue;
                }
            }
            $list[] = $synonym;
        }

        return $list;
    }

    /**
     * @return list<string>|null
     */
    public function getSynonymsOfLocale(string $locale): ?array
    {
        if (null === $this->synonyms) {
            return null;
        }

        return $this->synonyms[$locale] ?? null;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function setStatus(int $status): void
    {
        $this->status = $status;
    }

    public function getCreatorId(): ?string
    {
        return $this->creatorId;
    }

    public function setCreatorId(?string $creatorId): void
    {
        $this->creatorId = $creatorId;
    }

    public function isApproved(): bool
    {
        return self::STATUS_APPROVED === $this->status;
    }

    #[Groups([self::GROUP_LIST, ResolveEntitiesOutput::GROUP_READ])]
    #[Assert\Length(min: 1, max: 1, countUnit: Assert\Length::COUNT_GRAPHEMES)]
    public function getEmoji(): ?string
    {
        return $this->data[self::DATA_EMOJI] ?? null;
    }

    public function setEmoji(?string $emoji): void
    {
        if (null !== $emoji) {
            $this->data[self::DATA_EMOJI] = $emoji;
        } else {
            unset($this->data[self::DATA_EMOJI]);
        }
    }

    #[Groups([self::GROUP_LIST, ResolveEntitiesOutput::GROUP_READ])]
    #[Assert\CssColor]
    public function getColor(): ?string
    {
        return $this->data[self::DATA_COLOR] ?? null;
    }

    public function setColor(?string $color): void
    {
        if (null !== $color) {
            $this->data[self::DATA_COLOR] = $color;
        } else {
            unset($this->data[self::DATA_COLOR]);
        }
    }

    public function getImage(): ?ImageSet
    {
        return $this->image;
    }

    public function setImage(?ImageSet $image): void
    {
        $this->image = $image;
    }

    public function __toString(): string
    {
        return $this->value ?? $this->getId();
    }

    public function getNote(): ?string
    {
        return $this->note;
    }

    public function setNote(?string $note): void
    {
        $note = null !== $note ? trim($note) : null;
        $this->note = '' !== $note ? $note : null;
    }

    /**
     * @return array{attributes: int, humanAttributes: int}|null
     */
    public function getUsage(): ?array
    {
        return $this->usage;
    }

    /**
     * @param array{attributes: int, humanAttributes: int}|null $usage
     */
    public function setUsage(?array $usage): void
    {
        $this->usage = $usage;
    }

    public function getExternalId(): ?string
    {
        return $this->externalId;
    }

    public function setExternalId(?string $externalId): void
    {
        $this->externalId = $externalId;
    }

    public function getParent(): ?self
    {
        return $this->parent;
    }

    public function setParent(?self $parent): void
    {
        $this->parent = $parent;
    }

    #[Groups([self::GROUP_LIST])]
    public function getParentId(): ?string
    {
        return $this->parent?->getId();
    }

    /**
     * From the parent up to the top level, placeholders included. Indexed by ES; the client opens
     * the tree down to an entity with it. The collection provider preloads the ancestors of a page.
     *
     * @return string[]
     */
    #[Groups([self::GROUP_LIST])]
    public function getAncestorIds(): array
    {
        $ids = [];
        $ancestor = $this->parent;
        while (null !== $ancestor && \count($ids) < 100) {
            $ids[] = $ancestor->getId();
            $ancestor = $ancestor->getParent();
        }

        return $ids;
    }

    /**
     * @return Collection<int, self>
     */
    public function getChildren(): Collection
    {
        return $this->children;
    }

    public function getHierarchyDepth(): int
    {
        return $this->hierarchyDepth;
    }

    public function setHierarchyDepth(int $hierarchyDepth): void
    {
        $this->hierarchyDepth = $hierarchyDepth;
    }

    public function isPlaceholder(): bool
    {
        return $this->placeholder;
    }

    public function setPlaceholder(bool $placeholder): void
    {
        $this->placeholder = $placeholder;
    }

    /**
     * Ancestors from the top (placeholders left out): tells homonyms apart, e.g. "16e / Paris / Île-de-France".
     * The collection provider preloads the ancestors of a page.
     *
     * @return list<array{id: string, value: ?string, translations: ?array<string, string>}>
     */
    #[Groups([self::GROUP_LIST, ResolveEntitiesOutput::GROUP_READ])]
    public function getPath(): array
    {
        $path = [];
        $ancestor = $this->parent;
        while (null !== $ancestor && \count($path) < 100) {
            if (!$ancestor->isPlaceholder()) {
                array_unshift($path, [
                    'id' => $ancestor->getId(),
                    'value' => $ancestor->getValue(),
                    'translations' => $ancestor->getTranslations(),
                ]);
            }
            $ancestor = $ancestor->getParent();
        }

        return $path;
    }

    /**
     * The entity and its ancestors (placeholders left out): indexed with the attribute values,
     * so that searching an entity also finds the assets holding one of its descendants.
     *
     * @return string[]
     */
    public function getBranchIds(): array
    {
        return [$this->getId(), ...array_column($this->getPath(), 'id')];
    }

    public function getChildCount(): ?int
    {
        return $this->childCount;
    }

    public function setChildCount(?int $childCount): void
    {
        $this->childCount = $childCount;
    }

    #[Assert\Callback]
    public function validateHierarchy(ExecutionContextInterface $context): void
    {
        if ((null !== $this->parent || $this->placeholder) && null !== $this->list && !$this->list->isHierarchy()) {
            $context->buildViolation('The list is not a hierarchy')->atPath(null !== $this->parent ? 'parent' : 'placeholder')->addViolation();

            return;
        }
        if (null === $this->parent) {
            return;
        }

        if ($this->parent->getListId() !== $this->getListId()) {
            $context->buildViolation('The parent must belong to the same list')->atPath('parent')->addViolation();

            return;
        }

        $ancestor = $this->parent;
        while (null !== $ancestor) {
            if ($ancestor === $this) {
                $context->buildViolation('An entity cannot be its own ancestor')->atPath('parent')->addViolation();

                return;
            }
            $ancestor = $ancestor->getParent();
        }
    }
}
