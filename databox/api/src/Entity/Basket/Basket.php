<?php

declare(strict_types=1);

namespace App\Entity\Basket;

use Alchemy\AclBundle\AclObjectInterface;
use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use Alchemy\CoreBundle\Entity\Traits\CreatedAtTrait;
use Alchemy\CoreBundle\Entity\Traits\UpdatedAtTrait;
use Alchemy\ESBundle\Indexer\ESIndexableInterface;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\Api\Model\Input\AddToBasketInput;
use App\Api\Model\Input\BasketInput;
use App\Api\Model\Input\RemoveFromBasketInput;
use App\Api\Model\Output\BasketOutput;
use App\Api\Processor\AddToBasketProcessor;
use App\Api\Processor\ArchiveBasketProcessor;
use App\Api\Processor\InputMapperProcessor;
use App\Api\Processor\RemoveFromBasketProcessor;
use App\Api\Processor\UnarchiveBasketProcessor;
use App\Api\Provider\BasketCollectionProvider;
use App\Audit\AuditableInterface;
use App\Elasticsearch\BasketSearch;
use App\Entity\Traits\OwnerIdTrait;
use App\Entity\WithOwnerIdInterface;
use App\Repository\Basket\BasketRepository;
use App\Security\Voter\AbstractVoter;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use FOS\ElasticaBundle\Transformer\HighlightableModelInterface;
use Ramsey\Uuid\UuidInterface;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    shortName: 'basket',
    operations: [
        new GetCollection(
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            parameters: [
                'order' => new QueryParameter(
                    schema: [
                        'type' => 'string',
                        'enum' => BasketSearch::ORDERS,
                    ],
                    description: 'Sort (default: by name)',
                ),
                'query' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Search query on the name and description',
                    castToArray: false,
                ),
                'archived' => new QueryParameter(
                    schema: ['type' => 'boolean'],
                    description: 'List the archived baskets instead of the active ones',
                    castToArray: false,
                ),
                'includeArchived' => new QueryParameter(
                    schema: ['type' => 'boolean'],
                    description: 'List both the active and the archived baskets',
                    castToArray: false,
                ),
                'limit' => new QueryParameter(
                    schema: ['type' => 'integer'],
                    description: 'Page size (max 30)',
                    castToArray: false,
                ),
                'page' => new QueryParameter(
                    schema: ['type' => 'integer'],
                    castToArray: false,
                ),
            ],
        ),
        new Get(
            normalizationContext: [
                'groups' => [self::GROUP_READ],
            ],
            security: 'is_granted("'.AbstractVoter::READ.'", object)',
        ),
        new Delete(security: 'is_granted("'.AbstractVoter::DELETE.'", object)'),
        new Patch(
            normalizationContext: [
                'groups' => [self::GROUP_READ],
            ],
            security: 'is_granted("'.AbstractVoter::EDIT.'", object)',
            processor: InputMapperProcessor::class,
        ),
        new Post(
            uriTemplate: '/baskets/{id}/archive',
            normalizationContext: [
                'groups' => [self::GROUP_READ],
            ],
            deserialize: false,
            security: 'is_granted("'.AbstractVoter::EDIT.'", object)',
            processor: ArchiveBasketProcessor::class,
        ),
        new Post(
            uriTemplate: '/baskets/{id}/unarchive',
            normalizationContext: [
                'groups' => [self::GROUP_READ],
            ],
            deserialize: false,
            security: 'is_granted("'.AbstractVoter::EDIT.'", object)',
            processor: UnarchiveBasketProcessor::class,
        ),
        new Post(
            normalizationContext: [
                'groups' => [self::GROUP_READ],
            ],
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            extraProperties: [InputMapperProcessor::ENTITY_SECURITY_POST_VALIDATION => 'is_granted("'.AbstractVoter::CREATE.'", object)'],
            processor: InputMapperProcessor::class,
        ),
        new Post(
            uriTemplate: '/baskets/default/assets',
            normalizationContext: [
                'groups' => [self::GROUP_READ],
            ],
            input: AddToBasketInput::class,
            name: 'add_to_default_basket',
            processor: AddToBasketProcessor::class,
        ),
        new Post(
            uriTemplate: '/baskets/{id}/assets',
            normalizationContext: [
                'groups' => [self::GROUP_READ],
            ],
            security: 'is_granted("'.AbstractVoter::EDIT.'", object)',
            input: AddToBasketInput::class,
            name: 'add_to_basket',
            processor: AddToBasketProcessor::class,
        ),
        new Post(
            uriTemplate: '/baskets/{id}/remove',
            normalizationContext: [
                'groups' => [self::GROUP_READ],
            ],
            security: 'is_granted("'.AbstractVoter::EDIT.'", object)',
            input: RemoveFromBasketInput::class,
            name: 'remove_from_basket',
            processor: RemoveFromBasketProcessor::class,
        ),
    ],
    normalizationContext: [
        'groups' => [self::GROUP_LIST],
    ],
    input: BasketInput::class,
    output: BasketOutput::class,
    provider: BasketCollectionProvider::class,
)]
#[ORM\Index(columns: ['created_at', 'id'], name: 'basket_created_at_id_idx')]
#[ORM\Entity(repositoryClass: BasketRepository::class)]
class Basket extends AbstractUuidEntity implements AuditableInterface, WithOwnerIdInterface, AclObjectInterface, ESIndexableInterface, HighlightableModelInterface, \Stringable
{
    use OwnerIdTrait;
    use CreatedAtTrait;
    use UpdatedAtTrait;
    final public const int OBJECT_INDEX = 6;
    final public const string OBJECT_TYPE = 'basket';
    final public const string GROUP_READ = 'basket:read';
    final public const string GROUP_LIST = 'basket:index';
    final public const string GROUP_WRITE = 'basket:w';

    /**
     * Translation key (messages domain) of the name shown for a basket without a name.
     */
    final public const string DEFAULT_NAME_KEY = 'basket.default_name';

    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $name = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    /**
     * @var Collection<int, BasketAsset>|null
     */
    #[ORM\OneToMany(mappedBy: 'basket', targetEntity: BasketAsset::class)]
    #[ORM\JoinColumn(nullable: false)]
    private ?Collection $assets = null;

    /**
     * @var array<array<mixed>>|null
     */
    private ?array $highlights = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    protected ?\DateTimeImmutable $archivedAt = null;

    public function __construct(UuidInterface|string|null $id = null)
    {
        parent::__construct($id);
        $this->assets = new ArrayCollection();
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    /**
     * The basket created on the fly by "add to default basket" has no stored name:
     * it is displayed and indexed under a translated fallback name.
     */
    public function hasName(): bool
    {
        return null !== $this->name && '' !== trim($this->name);
    }

    public function setName(?string $name): void
    {
        $this->name = $name;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): void
    {
        $this->description = $description;
    }

    /**
     * @return Collection<int, BasketAsset>
     */
    public function getAssets(): Collection
    {
        return $this->assets;
    }

    /**
     * @param Collection<int, BasketAsset> $assets
     */
    public function setAssets(Collection $assets): void
    {
        $this->assets = $assets;
    }

    public function getAclOwnerId(): string
    {
        return $this->getOwnerId();
    }

    public function isObjectIndexable(): bool
    {
        return true;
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

    public function __toString(): string
    {
        return $this->getName() ?? 'Basket - '.$this->getId();
    }

    public function archive(): void
    {
        $this->archivedAt = new \DateTimeImmutable();
    }

    public function unarchive(): void
    {
        $this->archivedAt = null;
    }

    public function isArchived(): bool
    {
        return null !== $this->archivedAt;
    }
}
