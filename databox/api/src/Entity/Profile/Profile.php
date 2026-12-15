<?php

declare(strict_types=1);

namespace App\Entity\Profile;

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
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\RequestBody;
use App\Api\Model\Input\AddToProfileInput;
use App\Api\Model\Input\ProfileInput;
use App\Api\Model\Input\RemoveFromProfileInput;
use App\Api\Model\Output\ProfileOutput;
use App\Api\Processor\AddToProfileProcessor;
use App\Api\Processor\InputMapperProcessor;
use App\Api\Processor\RemoveFromProfileProcessor;
use App\Api\Processor\Sort\ProfileItemSortProcessor;
use App\Api\Provider\ProfileCollectionProvider;
use App\Api\Provider\UserDefaultProfileProvider;
use App\Audit\AuditableInterface;
use App\Entity\Traits\OwnerIdTrait;
use App\Entity\WithOwnerIdInterface;
use App\Repository\Profile\ProfileRepository;
use App\Security\Voter\AbstractVoter;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\UuidInterface;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    shortName: 'profile',
    operations: [
        new GetCollection(),
        // Declared before "/profiles/{id}", which would match it
        new Get(
            uriTemplate: '/profiles/user-default',
            openapi: new OpenApiOperation(
                summary: 'Default display profile of the current user',
                description: 'Among the default profiles the current user reads, the one applied while the user has not chosen one: a profile shared with them (owned or by ACL) wins over a public one, then the oldest. 404 without any.',
            ),
            normalizationContext: [
                'groups' => [self::GROUP_READ],
            ],
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            name: 'user_default_profile',
            provider: UserDefaultProfileProvider::class,
        ),
        new Get(
            normalizationContext: [
                'groups' => [self::GROUP_READ],
            ],
            security: 'is_granted("'.AbstractVoter::READ.'", object)',
        ),
        new Delete(security: 'is_granted("'.AbstractVoter::DELETE.'", object)'),
        new Post(
            uriTemplate: '/profiles/{id}/sort',
            status: 200,
            processor: ProfileItemSortProcessor::class,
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
            name: 'profile_item_post_sort'
        ),
        new Patch(
            normalizationContext: [
                'groups' => [self::GROUP_READ],
            ],
            security: 'is_granted("'.AbstractVoter::EDIT.'", object)',
            processor: InputMapperProcessor::class,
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
            uriTemplate: '/profiles/default/items',
            normalizationContext: [
                'groups' => [self::GROUP_READ],
            ],
            input: AddToProfileInput::class,
            name: 'add_to_default_profile',
            processor: AddToProfileProcessor::class,
        ),
        new Post(
            uriTemplate: '/profiles/{id}/items',
            normalizationContext: [
                'groups' => [self::GROUP_READ],
            ],
            security: 'is_granted("'.AbstractVoter::EDIT.'", object)',
            input: AddToProfileInput::class,
            name: 'add_to_profile',
            processor: AddToProfileProcessor::class,
        ),
        new Post(
            uriTemplate: '/profiles/{id}/remove',
            normalizationContext: [
                'groups' => [self::GROUP_READ],
            ],
            security: 'is_granted("'.AbstractVoter::EDIT.'", object)',
            input: RemoveFromProfileInput::class,
            name: 'remove_from_profile',
            processor: RemoveFromProfileProcessor::class,
        ),
    ],
    normalizationContext: [
        'groups' => [self::GROUP_LIST],
    ],
    input: ProfileInput::class,
    output: ProfileOutput::class,
    provider: ProfileCollectionProvider::class,
)]
#[ORM\Entity(repositoryClass: ProfileRepository::class)]
class Profile extends AbstractUuidEntity implements AuditableInterface, WithOwnerIdInterface, AclObjectInterface, \Stringable
{
    use OwnerIdTrait;
    use CreatedAtTrait;
    use UpdatedAtTrait;
    final public const int OBJECT_INDEX = 7;
    final public const string OBJECT_TYPE = 'profile';
    final public const string GROUP_READ = 'profile:read';
    final public const string GROUP_LIST = 'profile:index';
    final public const string GROUP_WRITE = 'profile:w';
    final public const string DEFAULT_NAME = 'My profile';

    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[ORM\Column(type: Types::STRING, length: 255, nullable: false)]
    private ?string $name = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $description = null;

    #[ORM\Column(type: Types::BOOLEAN, nullable: false)]
    private bool $public = false;

    /**
     * @var Collection<int, ProfileItem>|null
     */
    #[ORM\OneToMany(mappedBy: 'profile', targetEntity: ProfileItem::class)]
    #[ORM\JoinColumn(nullable: false)]
    private ?Collection $items = null;

    /**
     * Applied to its readers while they have not chosen a profile.
     */
    #[ORM\Column(type: Types::BOOLEAN, nullable: false, options: ['default' => false])]
    private bool $defaultProfile = false;

    #[ORM\OneToOne(targetEntity: ProfileData::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\JoinColumn(nullable: true)]
    private ?ProfileData $data = null;

    public function __construct(UuidInterface|string|null $id = null)
    {
        parent::__construct($id);
        $this->items = new ArrayCollection();
    }

    public function getName(): ?string
    {
        return $this->name;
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
     * @return Collection<int, ProfileItem>
     */
    public function getItems(): Collection
    {
        return $this->items;
    }

    public function isDefaultProfile(): bool
    {
        return $this->defaultProfile;
    }

    public function setDefaultProfile(bool $defaultProfile): void
    {
        $this->defaultProfile = $defaultProfile;
    }

    public function getAclOwnerId(): string
    {
        return $this->getOwnerId();
    }

    public function __toString(): string
    {
        return $this->getName() ?? 'Profile - '.$this->getId();
    }

    public function isPublic(): bool
    {
        return $this->public;
    }

    public function setPublic(bool $public): void
    {
        $this->public = $public;
    }

    public function getData(): ?ProfileData
    {
        return $this->data;
    }

    public function setData(?ProfileData $data): void
    {
        $this->data = $data;
    }

    /**
     * @param array<string, mixed> $data
     */
    public function assignData(array $data): void
    {
        $this->data ??= new ProfileData();
        $this->data->setData($data);
    }
}
