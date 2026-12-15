<?php

declare(strict_types=1);

namespace App\Entity\SavedSearch;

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
use App\Api\Model\Input\SavedSearchInput;
use App\Api\Model\Output\SavedSearchOutput;
use App\Api\Processor\InputMapperProcessor;
use App\Api\Provider\SavedSearchCollectionProvider;
use App\Audit\AuditableInterface;
use App\Entity\Traits\OwnerIdTrait;
use App\Entity\WithOwnerIdInterface;
use App\Model\SavedSearchPrivacyEnum;
use App\Repository\SavedSearch\SavedSearchRepository;
use App\Security\Voter\AbstractVoter;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\UuidInterface;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    shortName: 'saved-search',
    operations: [
        new GetCollection(
            normalizationContext: [
                'groups' => [self::GROUP_LIST],
            ],
            parameters: [
                'query' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Contains match on the name',
                    castToArray: false,
                ),
                'limit' => new QueryParameter(
                    schema: ['type' => 'integer'],
                    description: 'Page size (default 30, max 100)',
                    castToArray: false,
                ),
                'page' => new QueryParameter(
                    schema: ['type' => 'integer'],
                    castToArray: false,
                ),
            ],
        ),
        new Get(security: 'is_granted("'.AbstractVoter::READ.'", object)'),
        new Delete(security: 'is_granted("'.AbstractVoter::DELETE.'", object)'),
        new Patch(
            security: 'is_granted("'.AbstractVoter::EDIT.'", object)',
            processor: InputMapperProcessor::class,
        ),
        new Post(
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            extraProperties: [InputMapperProcessor::ENTITY_SECURITY_POST_VALIDATION => 'is_granted("'.AbstractVoter::CREATE.'", object)'],
            processor: InputMapperProcessor::class,
        ),
    ],
    normalizationContext: [
        'groups' => [self::GROUP_LIST, self::GROUP_READ],
    ],
    input: SavedSearchInput::class,
    output: SavedSearchOutput::class,
    provider: SavedSearchCollectionProvider::class,
)]
#[ORM\Entity(repositoryClass: SavedSearchRepository::class)]
class SavedSearch extends AbstractUuidEntity implements AuditableInterface, WithOwnerIdInterface, AclObjectInterface, \Stringable
{
    use OwnerIdTrait;
    use CreatedAtTrait;
    use UpdatedAtTrait;
    final public const int OBJECT_INDEX = 8;
    final public const string OBJECT_TYPE = 'saved_search';
    final public const string GROUP_READ = 'ssearch:r';
    final public const string GROUP_LIST = 'ssearch:i';
    final public const string GROUP_WRITE = 'ssearch:w';

    #[Assert\NotBlank]
    #[Assert\Length(max: 255)]
    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $name = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: false, enumType: SavedSearchPrivacyEnum::class, options: ['default' => SavedSearchPrivacyEnum::Secret->value])]
    private SavedSearchPrivacyEnum $privacy = SavedSearchPrivacyEnum::Secret;

    /**
     * @var array<string, mixed>
     */
    #[ORM\Column(type: Types::JSON, nullable: false)]
    private array $data = [];

    public function __construct(UuidInterface|string|null $id = null)
    {
        parent::__construct($id);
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
        return $this->getOwnerId();
    }

    public function __toString(): string
    {
        return $this->getName() ?? 'SavedSearch - '.$this->getId();
    }

    public function getPrivacy(): SavedSearchPrivacyEnum
    {
        return $this->privacy;
    }

    public function setPrivacy(SavedSearchPrivacyEnum $privacy): void
    {
        $this->privacy = $privacy;
    }
}
