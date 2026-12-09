<?php

declare(strict_types=1);

namespace App\Entity\Integration;

use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use Alchemy\CoreBundle\Entity\Traits\CreatedAtTrait;
use Alchemy\CoreBundle\Entity\Traits\UpdatedAtTrait;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Link;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\Api\Filter\ExactSearchFilter;
use App\Api\Model\Output\IntegrationDataOutput;
use App\Api\Provider\IntegrationDataProvider;
use Arthem\ObjectReferenceBundle\Mapping\Attribute\ObjectReference;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    shortName: 'integration-data',
    operations: [
        new Get(security: 'is_granted("READ", object)'),
        new Delete(security: 'is_granted("DELETE", object)'),
        new Patch(security: 'is_granted("EDIT", object)'),
        new Post(securityPostDenormalize: 'is_granted("CREATE", object)'),
    ],
    normalizationContext: [
        'groups' => [IntegrationData::GROUP_LIST],
    ],
    output: IntegrationDataOutput::class
)]
#[ApiResource(
    uriTemplate: '/integrations/{integrationId}/data',
    shortName: 'integration-data',
    operations: [
        new GetCollection(
            provider: IntegrationDataProvider::class,
            parameters: [
                'integration' => new QueryParameter(
                    filter: ExactSearchFilter::class,
                    property: 'integration',
                ),
                'integration[]' => new QueryParameter(property: 'integration', openApi: false),
                'objectType' => new QueryParameter(
                    filter: ExactSearchFilter::class,
                    property: 'objectType',
                ),
                'objectType[]' => new QueryParameter(property: 'objectType', openApi: false),
                'objectId' => new QueryParameter(
                    filter: ExactSearchFilter::class,
                    property: 'objectId',
                ),
                'objectId[]' => new QueryParameter(property: 'objectId', openApi: false),
                'userId' => new QueryParameter(
                    filter: ExactSearchFilter::class,
                    property: 'userId',
                ),
                'userId[]' => new QueryParameter(property: 'userId', openApi: false),
            ],
        ),
    ],
    uriVariables: [
        'integrationId' => new Link(
            toProperty: 'integration',
            fromClass: WorkspaceIntegration::class
        ),
    ],
    normalizationContext: [
        'groups' => [IntegrationData::GROUP_LIST],
    ],
)]
#[ORM\Entity]
#[ORM\Index(columns: ['integration_id', 'object_type', 'object_id'], name: 'int_obj_idx')]
#[ORM\Index(columns: ['integration_id', 'name'], name: 'int_nam_idx')]
#[ORM\Index(name: 'int_uuid_val_idx', columns: ['value'], options: ['where' => '(length(value) = '.self::INDEXED_VALUE_LENGTH.')'])]
class IntegrationData extends AbstractUuidEntity
{
    use CreatedAtTrait;
    use UpdatedAtTrait;
    final public const string GROUP_READ = 'int-data:read';
    final public const string GROUP_LIST = 'int-data:index';
    final public const string GROUP_WRITE = 'int-data:w';

    /**
     * Only UUID-long values are indexed: the value also holds large JSON payloads that
     * exceed the btree row size. A lookup by ID must repeat LENGTH(value) = this length.
     */
    final public const int INDEXED_VALUE_LENGTH = 36;

    #[ORM\ManyToOne(targetEntity: WorkspaceIntegration::class, inversedBy: 'data')]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    private ?WorkspaceIntegration $integration = null;

    #[ORM\Column(type: Types::STRING, length: 100, nullable: true)]
    #[Groups([self::GROUP_LIST, WorkspaceIntegration::GROUP_LIST])]
    #[Assert\NotBlank]
    private ?string $name = null;

    #[ORM\Column(type: Types::STRING, length: 100, nullable: true)]
    #[Groups([self::GROUP_LIST, WorkspaceIntegration::GROUP_LIST])]
    private ?string $keyId = null;

    #[ORM\Column(type: Types::STRING, length: 36, nullable: true)]
    #[Groups([self::GROUP_LIST, WorkspaceIntegration::GROUP_LIST])]
    private ?string $userId = null;

    #[ORM\Column(type: Types::TEXT, nullable: false)]
    #[Groups([self::GROUP_LIST, WorkspaceIntegration::GROUP_LIST])]
    #[Assert\NotNull]
    private mixed $value = null;

    #[ORM\Column(type: Types::STRING, length: 36, nullable: true)]
    #[ObjectReference(keyLength: 15)]
    private \Closure|AbstractUuidEntity|null $object = null;
    private ?string $objectType = null; // @phpstan-ignore property.unusedType (written by the ObjectReference listener through reflection)
    private ?string $objectId = null; // @phpstan-ignore property.unusedType (written by the ObjectReference listener through reflection)

    public function getIntegration(): ?WorkspaceIntegration
    {
        return $this->integration;
    }

    public function setIntegration(?WorkspaceIntegration $integration): void
    {
        $this->integration = $integration;
    }

    public function getName(): ?string
    {
        return $this->name;
    }

    public function setName(?string $name): void
    {
        $this->name = $name;
    }

    public function getValue(): mixed
    {
        return $this->value;
    }

    public function setValue(mixed $value): void
    {
        $this->value = $value;
    }

    public function getKeyId(): ?string
    {
        return $this->keyId;
    }

    public function setKeyId(?string $keyId): void
    {
        $this->keyId = $keyId;
    }

    public function getUserId(): ?string
    {
        return $this->userId;
    }

    public function setUserId(?string $userId): void
    {
        $this->userId = $userId;
    }

    public function getObject(): ?AbstractUuidEntity
    {
        if ($this->object instanceof \Closure) {
            $this->object = $this->object->call($this);
        }

        return $this->object;
    }

    public function setObject(?AbstractUuidEntity $object): void
    {
        $this->object = $object;
    }

    public function getObjectType(): ?string
    {
        return $this->objectType;
    }

    public function getObjectId(): ?string
    {
        return $this->objectId;
    }
}
