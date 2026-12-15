<?php

declare(strict_types=1);

namespace App\Entity\Template;

use Alchemy\AclBundle\AclObjectInterface;
use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use Alchemy\CoreBundle\Entity\Traits\CreatedAtTrait;
use Alchemy\CoreBundle\Entity\Traits\UpdatedAtTrait;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\Api\Filter\ExactSearchFilter;
use App\Api\Model\Input\Template\AssetDataTemplateInput;
use App\Api\Model\Output\Template\AssetDataTemplateOutput;
use App\Api\Processor\InputMapperProcessor;
use App\Api\Provider\AssetDataTemplateCollectionProvider;
use App\Audit\AuditableInterface;
use App\Elasticsearch\Filter\ElasticsearchFilterInterface;
use App\Entity\Core\Collection;
use App\Entity\Traits\OwnerIdTrait;
use App\Entity\Traits\WorkspaceTrait;
use App\Entity\WithOwnerIdInterface;
use App\Repository\Core\AssetDataTemplateRepository;
use App\Validator\SameWorkspaceConstraint;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection as DoctrineCollection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Table]
#[ORM\Entity(repositoryClass: AssetDataTemplateRepository::class)]
#[ApiResource(
    shortName: 'asset-data-template',
    operations: [
        new Get(
            normalizationContext: [
                'groups' => [
                    AssetDataTemplate::GROUP_LIST,
                    AssetDataTemplate::GROUP_READ,
                ],
            ],
            security: 'is_granted("READ", object)'
        ),
        new Patch(
            normalizationContext: [
                'groups' => [
                    AssetDataTemplate::GROUP_LIST,
                    AssetDataTemplate::GROUP_READ,
                ],
            ],
            security: 'is_granted("EDIT", object)',
            processor: InputMapperProcessor::class,
        ),
        new Delete(security: 'is_granted("DELETE", object)'),
        new GetCollection(
            parameters: [
                'workspace' => new QueryParameter(
                    filter: ExactSearchFilter::class,
                    property: 'workspace',
                    description: 'Workspace ID or IRI (mandatory without "collection")',
                    extraProperties: [ElasticsearchFilterInterface::ES_FIELD => 'workspaceId'],
                ),
                'workspace[]' => new QueryParameter(property: 'workspace', openApi: false),
                'collection' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Collection ID or IRI: templates of this collection, of its ancestors (when they include their children) and of the workspace',
                    castToArray: false,
                ),
                'query' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Search query on the name',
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
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            extraProperties: [InputMapperProcessor::ENTITY_SECURITY => 'is_granted("CREATE", object)'],
            processor: InputMapperProcessor::class,
        ),
    ],
    normalizationContext: [
        'groups' => [AssetDataTemplate::GROUP_LIST],
    ],
    input: AssetDataTemplateInput::class,
    output: AssetDataTemplateOutput::class,
    provider: AssetDataTemplateCollectionProvider::class,
)]
#[SameWorkspaceConstraint(
    properties: ['workspace', 'collection.workspace', 'attributes.workspace']
)]
class AssetDataTemplate extends AbstractUuidEntity implements AuditableInterface, AclObjectInterface, WithOwnerIdInterface, \Stringable
{
    use OwnerIdTrait;
    use CreatedAtTrait;
    use UpdatedAtTrait;
    use WorkspaceTrait;
    final public const int OBJECT_INDEX = 5;
    final public const string OBJECT_TYPE = 'data_template';
    final public const string GROUP_READ = 'adt:read';
    final public const string GROUP_LIST = 'adt:index';

    /**
     * Template name.
     */
    #[ORM\Column(type: Types::STRING, length: 255, nullable: false)]
    #[Assert\NotBlank]
    private ?string $name = null;

    #[ORM\Column(type: Types::BOOLEAN, nullable: false)]
    #[Groups([AssetDataTemplate::GROUP_READ])]
    private bool $public = false;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    #[Groups([AssetDataTemplate::GROUP_READ])]
    private ?string $assetName = null;

    /**
     * @var DoctrineCollection<int, TemplateAttribute>|null
     */
    #[ORM\OneToMany(mappedBy: 'template', targetEntity: TemplateAttribute::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[Groups([AssetDataTemplate::GROUP_READ])]
    private ?DoctrineCollection $attributes = null;

    #[ORM\ManyToOne(targetEntity: Collection::class)]
    #[ORM\JoinColumn(nullable: true)]
    private ?Collection $collection = null;

    #[ORM\Column(type: Types::BOOLEAN)]
    private bool $includeCollectionChildren = false;

    #[ORM\Column(type: Types::SMALLINT, nullable: true)]
    private ?int $privacy = null;

    /**
     * @var array<string, mixed>
     */
    #[ORM\Column(type: Types::JSON)]
    private array $data = [];

    public function __construct()
    {
        parent::__construct();
        $this->attributes = new ArrayCollection();
    }

    public function isPublic(): bool
    {
        return $this->public;
    }

    public function setPublic(bool $public): void
    {
        $this->public = $public;
    }

    public function getAssetName(): ?string
    {
        return $this->assetName;
    }

    public function setAssetName(?string $assetName): void
    {
        $this->assetName = $assetName;
    }

    /**
     * @return DoctrineCollection<int, TemplateAttribute>|null
     */
    public function getAttributes(): ?DoctrineCollection
    {
        return $this->attributes;
    }

    /**
     * @param DoctrineCollection<int, TemplateAttribute>|null $attributes
     */
    public function setAttributes(?DoctrineCollection $attributes): void
    {
        $this->attributes = $attributes;
    }

    public function getCollection(): ?Collection
    {
        return $this->collection;
    }

    public function setCollection(?Collection $collection): void
    {
        $this->collection = $collection;
    }

    /**
     * @return array<string, mixed>
     */
    public function getData(): array
    {
        return $this->data;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function setData(array $data): void
    {
        $this->data = $data;
    }

    public function getAclOwnerId(): string
    {
        return $this->getOwnerId() ?? 'anon.';
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): void
    {
        $this->name = $name;
    }

    public function getPrivacy(): ?int
    {
        return $this->privacy;
    }

    public function setPrivacy(?int $privacy): void
    {
        $this->privacy = $privacy;
    }

    public function addAttribute(TemplateAttribute $attribute): void
    {
        $attribute->setTemplate($this);
        $this->attributes->add($attribute);
    }

    public function removeAttribute(TemplateAttribute $attribute): void
    {
        $this->attributes->removeElement($attribute);
    }

    public function __toString(): string
    {
        return $this->getName() ?? $this->getId();
    }

    public function isIncludeCollectionChildren(): bool
    {
        return $this->includeCollectionChildren;
    }

    public function getCollectionDepth(): int
    {
        return $this->collection ? $this->collection->getPathDepth() + 1 : 0;
    }

    public function getCollectionId(): ?string
    {
        return $this->collection?->getId();
    }

    public function setIncludeCollectionChildren(bool $includeCollectionChildren): void
    {
        $this->includeCollectionChildren = $includeCollectionChildren;
    }
}
