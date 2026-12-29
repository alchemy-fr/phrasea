<?php

declare(strict_types=1);

namespace App\Entity\Core;

use Alchemy\AclBundle\AclObjectInterface;
use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use Alchemy\CoreBundle\Entity\Traits\CreatedAtTrait;
use Alchemy\CoreBundle\Entity\Traits\UpdatedAtTrait;
use Alchemy\ESBundle\Indexer\ESIndexableDeleteDependencyInterface;
use Alchemy\ESBundle\Indexer\ESIndexableDependencyInterface;
use Alchemy\ESBundle\Indexer\ESIndexableInterface;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Link;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\Put;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use App\Api\Model\Input\CollectionInput;
use App\Api\Model\Input\CollectionsDeleteInput;
use App\Api\Model\Input\CollectionsRestoreInput;
use App\Api\Model\Input\FollowInput;
use App\Api\Model\Output\CollectionOutput;
use App\Api\Model\Output\CollectionPrivacyInfoOutput;
use App\Api\Model\Output\ESDocumentStateOutput;
use App\Api\Processor\CollectionsDeleteProcessor;
use App\Api\Processor\CollectionsRestoreProcessor;
use App\Api\Processor\FollowProcessor;
use App\Api\Processor\InputMapperProcessor;
use App\Api\Processor\ItemElasticsearchDocumentSyncProcessor;
use App\Api\Processor\MoveCollectionProcessor;
use App\Api\Processor\UnfollowProcessor;
use App\Api\Provider\CollectionPrivacyInfoProvider;
use App\Api\Provider\CollectionProvider;
use App\Api\Provider\ItemElasticsearchDocumentProvider;
use App\Audit\AuditableInterface;
use App\Entity\FollowableInterface;
use App\Entity\ObjectDisplayableNameInterface;
use App\Entity\Traits\DeletedAtTrait;
use App\Entity\Traits\ExtraMetadataTrait;
use App\Entity\Traits\LocaleTrait;
use App\Entity\Traits\NotificationSettingsTrait;
use App\Entity\Traits\OwnerIdTrait;
use App\Entity\Traits\TranslationsTrait;
use App\Entity\Traits\WorkspacePrivacyTrait;
use App\Entity\Traits\WorkspaceTrait;
use App\Entity\TranslatableInterface;
use App\Entity\WithOwnerIdInterface;
use App\Repository\Core\CollectionRepository;
use App\Security\Voter\AbstractVoter;
use App\Util\NaturalSortKey;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection as DoctrineCollection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use FOS\ElasticaBundle\Transformer\HighlightableModelInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\MaxDepth;
use Symfony\Component\Serializer\Normalizer\AbstractObjectNormalizer;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    shortName: 'collection',
    operations: [
        new Get(
            security: 'is_granted("'.AbstractVoter::READ.'", object)'
        ),
        new Get(
            uriTemplate: '/collections/{id}/ascendants',
            normalizationContext: [
                AbstractObjectNormalizer::ENABLE_MAX_DEPTH => true,
                'groups' => [
                    self::GROUP_LIST,
                    self::GROUP_READ,
                    self::GROUP_ABSOLUTE_NAME,
                    self::GROUP_ASCENDANTS,
                ],
            ],
            security: 'is_granted("'.AbstractVoter::READ.'", object)',
            name: 'collection_ascendants',
        ),
        new Delete(security: 'is_granted("DELETE", object)'),
        new Patch(security: 'is_granted("EDIT", object)', processor: InputMapperProcessor::class),
        new Put(
            uriTemplate: '/collections/{id}/move/{dest}',
            uriVariables: [
                'dest' => new Link(fromClass: Collection::class, identifiers: ['id'], expandedValue: '{dest}'),
                'id' => new Link(fromClass: Collection::class, identifiers: ['id']),
            ],
            openapi: new OpenApiOperation(
                parameters: [
                    new OpenApiParameter(
                        name: 'dest',
                        in: 'path',
                        description: 'The destination collection ID',
                        required: true,
                    ),
                ],
            ),
            security: 'is_granted("DELETE", object)',
            deserialize: false,
            name: 'put_move',
            processor: MoveCollectionProcessor::class
        ),
        new GetCollection(
            normalizationContext: [
                AbstractObjectNormalizer::ENABLE_MAX_DEPTH => true,
                'groups' => [
                    self::GROUP_LIST,
                    self::GROUP_CHILDREN,
                ],
            ],
            parameters: [
                'workspaces' => new QueryParameter(
                    schema: ['type' => 'array<string>'],
                    description: 'Workspaces ID',
                ),
                'parents' => new QueryParameter(
                    schema: ['type' => 'array<string>'],
                    description: 'Parent collections',
                ),
                'parent' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Parent collection',
                ),
                'query' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Search query on the name ("in:trash", "in:all" to include deleted collections); searches the whole sub-tree of the parent, or all the collections without parent',
                    castToArray: false,
                ),
                'deep' => new QueryParameter(
                    schema: ['type' => 'boolean'],
                    description: 'Also list the descendants of the parent, or of the root collections without parent (default: only with a "query")',
                    castToNativeType: true,
                    castToArray: false,
                ),
                'limit' => new QueryParameter(
                    schema: ['type' => 'integer'],
                    description: 'Page size (max 50)',
                    castToArray: false,
                ),
                'page' => new QueryParameter(
                    schema: ['type' => 'integer'],
                    castToArray: false,
                ),
            ],
        ),
        new Post(
            extraProperties: [InputMapperProcessor::ENTITY_SECURITY => 'is_granted("CREATE", object)'],
            processor: InputMapperProcessor::class,
        ),
        new Get(
            uriTemplate: '/collections/{id}/es-document',
            output: ESDocumentStateOutput::class,
            name: 'collection_es_document',
            provider: ItemElasticsearchDocumentProvider::class,
        ),
        new Get(
            uriTemplate: '/collections/{id}/privacy',
            normalizationContext: [],
            output: CollectionPrivacyInfoOutput::class,
            name: 'collection_privacy',
            provider: CollectionPrivacyInfoProvider::class,
        ),
        new Post(
            uriTemplate: '/collections/{id}/es-document-sync',
            input: false,
            validate: false,
            name: 'collection_sync_es_document',
            processor: ItemElasticsearchDocumentSyncProcessor::class,
            throwOnNotFound: true,
        ),
        new Post(
            uriTemplate: '/collections/{id}/follow',
            input: FollowInput::class,
            processor: FollowProcessor::class,
        ),
        new Post(
            uriTemplate: '/collections/{id}/unfollow',
            input: FollowInput::class,
            processor: UnfollowProcessor::class,
        ),
        new Post(
            uriTemplate: '/collections/delete-multiple',
            description: 'Delete multiple collections by IDs',
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            input: CollectionsDeleteInput::class,
            name: 'collection_delete_multiple',
            processor: CollectionsDeleteProcessor::class,
        ),
        new Post(
            uriTemplate: '/collections/restore-multiple',
            description: 'Restore multiple collections by IDs',
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            input: CollectionsRestoreInput::class,
            name: 'collection_restore_multiple',
            processor: CollectionsRestoreProcessor::class,
        ),
    ],
    normalizationContext: [
        AbstractObjectNormalizer::ENABLE_MAX_DEPTH => true,
        'groups' => [
            self::GROUP_LIST,
            self::GROUP_READ,
            self::GROUP_ABSOLUTE_NAME,
        ],
    ],
    input: CollectionInput::class,
    output: CollectionOutput::class,
    provider: CollectionProvider::class,
)]
#[ORM\Table]
#[ORM\UniqueConstraint(name: 'uniq_coll_ws_key', columns: ['workspace_id', 'key'])]
#[ORM\Index(columns: ['created_at', 'id'], name: 'collection_created_at_id_idx')]
#[ORM\Entity(repositoryClass: CollectionRepository::class)]
class Collection extends AbstractUuidEntity implements AuditableInterface, FollowableInterface, WithOwnerIdInterface, AclObjectInterface, TranslatableInterface, ESIndexableDependencyInterface, ESIndexableDeleteDependencyInterface, ESIndexableInterface, HighlightableModelInterface, ObjectDisplayableNameInterface, \Stringable
{
    use CreatedAtTrait;
    use UpdatedAtTrait;
    use DeletedAtTrait;
    use WorkspaceTrait;
    use OwnerIdTrait;
    use LocaleTrait;
    use WorkspacePrivacyTrait;
    use NotificationSettingsTrait;
    use ExtraMetadataTrait;
    use TranslationsTrait;

    final public const int OBJECT_INDEX = 2;
    final public const string OBJECT_TYPE = 'collection';

    final public const string GROUP_READ = 'coll:r';
    final public const string GROUP_LIST = 'coll:i';
    final public const string GROUP_CHILDREN = 'coll:ic';
    final public const string GROUP_ABSOLUTE_NAME = 'coll:absName';
    final public const string GROUP_ASCENDANTS = 'coll:ascendants';

    final public const string EVENT_ASSET_ADD = 'asset:add';
    final public const string EVENT_ASSET_UPDATE = 'asset:update';
    final public const string EVENT_ASSET_NEW_COMMENT = 'asset:new_comment';
    final public const string EVENT_ASSET_REMOVE = 'asset:remove';

    final public const string TR_FIELD_NAME = 'name';
    final public const string SORT_SEP = "\u{1F}";

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    private ?string $name = null;

    #[ORM\ManyToOne(targetEntity: Collection::class, inversedBy: 'children')]
    #[ORM\JoinColumn(nullable: true)]
    #[MaxDepth(1)]
    private ?self $parent = null;

    /**
     * @var DoctrineCollection<int, self>|null
     */
    #[ORM\OneToMany(mappedBy: 'parent', targetEntity: Collection::class)]
    #[ORM\JoinColumn(nullable: true)]
    #[MaxDepth(1)]
    private ?DoctrineCollection $children = null;

    /**
     * Virtual.
     */
    private ?bool $hasChildren = null;

    /**
     * No "remove" cascade: it would load every relation of the collection, which may hold
     * a very large number of assets. CollectionDelete deletes them with a single query.
     *
     * @var DoctrineCollection<int, CollectionAsset>|null
     */
    #[ORM\OneToMany(mappedBy: 'collection', targetEntity: CollectionAsset::class, cascade: ['persist'])]
    private ?DoctrineCollection $assets = null;

    /**
     * @var DoctrineCollection<int, Asset>|null
     */
    #[ORM\OneToMany(mappedBy: 'referenceCollection', targetEntity: Asset::class)]
    private ?DoctrineCollection $referenceAssets = null;

    #[ORM\OneToOne(targetEntity: Asset::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?Asset $storyAsset = null;

    #[ORM\ManyToOne(targetEntity: Workspace::class, inversedBy: 'collections')]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    protected ?Workspace $workspace = null;

    /**
     * Unique key by workspace. Used to prevent duplicates.
     */
    #[ORM\Column(type: Types::STRING, length: 4096, nullable: true)]
    private ?string $key = null;

    /**
     * @var array<string, mixed>|null
     */
    #[Groups(['_'])]
    private ?array $relationExtraMetadata = null;

    /**
     * @var array<array<mixed>>|null
     */
    private ?array $highlights = null;

    public function __construct()
    {
        parent::__construct();
        $this->children = new ArrayCollection();
        $this->assets = new ArrayCollection();
        $this->referenceAssets = new ArrayCollection();
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): void
    {
        $this->name = $name;
    }

    /**
     * Every translation of the name (all locales), indexed for the text search.
     *
     * @return list<string>
     */
    public function getTranslatedNames(): array
    {
        return array_values(array_filter(
            $this->getFieldTranslations(self::TR_FIELD_NAME),
            static fn (mixed $name): bool => \is_string($name) && '' !== $name,
        ));
    }

    public function getParent(): ?self
    {
        return $this->parent;
    }

    public function setParent(?self $parent): void
    {
        if (null !== $parent && $parent->getWorkspace() !== $this->getWorkspace()) {
            throw new BadRequestHttpException('Cannot add a sub-collection in a different workspace');
        }

        $this->parent = $parent;
    }

    public function getSortName(): string
    {
        return NaturalSortKey::fromString($this->name);
    }

    /**
     * Sort key of every translation of the name: "<position>SORT_SEP<normalized locale>SORT_SEP<key>".
     *
     * The doc values of a multi-valued keyword come back sorted and deduplicated: the position prefix restores the
     * order of the translations, on which the choice of the displayed one depends (LocaleUtil::getBestLocale(),
     * ported in CollectionSearch::SORT_SCRIPT).
     *
     * @return list<string>
     */
    public function getSortNames(): array
    {
        $sortNames = [];
        $i = 0;
        foreach ($this->getFieldTranslationsByLocale(self::TR_FIELD_NAME) as $locale => $value) {
            $position = $i++;
            if (!\is_scalar($value) || '' === (string) $value) {
                continue;
            }

            $sortNames[] = sprintf('%04d', $position).self::SORT_SEP.$locale.self::SORT_SEP.NaturalSortKey::fromString((string) $value);
        }

        return $sortNames;
    }

    /**
     * @return DoctrineCollection<int, self>
     */
    public function getChildren(): DoctrineCollection
    {
        return $this->children;
    }

    /**
     * @return DoctrineCollection<int, CollectionAsset>
     */
    public function getAssets(): DoctrineCollection
    {
        return $this->assets;
    }

    /**
     * @return DoctrineCollection<int, Asset>
     */
    public function getReferenceAssets(): DoctrineCollection
    {
        return $this->referenceAssets;
    }

    public function getAbsolutePath(): string
    {
        $path = '/'.$this->getId();
        if (null !== $this->parent) {
            return $this->parent->getAbsolutePath().$path;
        }

        return $path;
    }

    public function getPathDepth(): int
    {
        $depth = 0;
        $ptr = $this;
        while (null !== $ptr = $ptr->parent) {
            ++$depth;
        }

        return $depth;
    }

    public function isRoot(): bool
    {
        return null === $this->parent;
    }

    /**
     * Used by ES.
     *
     * @return list<int>
     */
    public function getPrivacyRoots(): array
    {
        return array_keys(array_filter($this->computePrivacyRoots(), fn (bool $r): bool => $r));
    }

    /**
     * @return array<int, bool>
     */
    private function computePrivacyRoots(): array
    {
        $roots = [];
        for ($i = WorkspaceItemPrivacyInterface::PRIVATE_IN_WORKSPACE; $i <= WorkspaceItemPrivacyInterface::PUBLIC; ++$i) {
            $roots[$i] = $this->privacy >= $i;
        }

        if (null !== $this->parent) {
            $parentRoots = $this->parent->computePrivacyRoots();
            foreach ($parentRoots as $i => $root) {
                if ($root) {
                    $roots[$i] = false;
                }
            }
        }

        return $roots;
    }

    public function getInheritedPrivacy(): ?int
    {
        return $this->parent?->getBestPrivacyInParentHierarchy();
    }

    public function getBestPrivacyInParentHierarchy(): int
    {
        $bestPrivacy = $this->privacy;

        // Early return if best
        if (WorkspaceItemPrivacyInterface::PUBLIC === $bestPrivacy) {
            return $this->privacy;
        }

        if (
            null !== $this->parent
            && ($better = $this->parent->getBestPrivacyInParentHierarchy()) > $bestPrivacy
        ) {
            return $better;
        }

        return $bestPrivacy;
    }

    public function isVisible(): bool
    {
        return $this->privacy >= WorkspaceItemPrivacyInterface::PRIVATE;
    }

    public function getAbsoluteName(): ?string
    {
        $path = $this->getName();
        if (null !== $this->parent) {
            return $this->parent->getAbsoluteName().' / '.$path;
        }

        return $path;
    }

    public function getAclOwnerId(): string
    {
        return $this->getOwnerId() ?? '';
    }

    public function __toString(): string
    {
        return $this->getAbsoluteName() ?? $this->getId();
    }

    public function getKey(): ?string
    {
        return $this->key;
    }

    public function setKey(?string $key): void
    {
        $this->key = $key;
    }

    public function getHasChildren(): ?bool
    {
        return $this->hasChildren;
    }

    /**
     * @internal
     */
    public function setHasChildren(?bool $hasChildren): void
    {
        $this->hasChildren = $hasChildren;
    }

    public function getIndexableDeleteDependencies(): array
    {
        if ($this->parent) {
            return [$this->parent];
        }

        return [];
    }

    public function isObjectIndexable(): bool
    {
        return null === $this->workspace->getDeletedAt() && !$this->isStory();
    }

    public function getFollowEvents(): array
    {
        return [
            self::EVENT_ASSET_ADD,
            self::EVENT_ASSET_REMOVE,
            self::EVENT_ASSET_NEW_COMMENT,
            self::EVENT_ASSET_UPDATE,
        ];
    }

    public function getObjectType(): string
    {
        return self::OBJECT_TYPE;
    }

    public function getObjectDisplayName(): string
    {
        return sprintf('Collection %s', $this->getName() ?: $this->getId());
    }

    /**
     * @return array<string, mixed>
     */
    public function getRelationExtraMetadata(): array
    {
        return $this->relationExtraMetadata ?? [];
    }

    /**
     * @param array<string, mixed>|null $relationExtraMetadata
     */
    public function setRelationExtraMetadata(?array $relationExtraMetadata): void
    {
        $this->relationExtraMetadata = $relationExtraMetadata;
    }

    public function isStory(): bool
    {
        return null !== $this->storyAsset;
    }

    public function getStoryAsset(): ?Asset
    {
        return $this->storyAsset;
    }

    /*
     * @internal Call setStoryCollection only
     */
    public function setStoryAsset(?Asset $storyAsset): void
    {
        if ($storyAsset && null !== $this->getName()) {
            throw new \LogicException('Story collection should not have a name');
        }
        $this->storyAsset = $storyAsset;
    }

    public function isDeleted(): bool
    {
        return null !== $this->deletedAt
            || $this->parent?->isDeleted()
            || $this->workspace->isDeleted();
    }

    /**
     * @param array<array<mixed>> $highlights
     */
    public function setElasticHighlights(array $highlights): void
    {
        $this->highlights = $highlights;
    }

    /**
     * @return array<array<mixed>>|null
     */
    public function getElasticHighlights(): ?array
    {
        return $this->highlights;
    }
}
