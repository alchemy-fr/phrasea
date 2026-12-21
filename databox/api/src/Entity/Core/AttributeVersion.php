<?php

declare(strict_types=1);

namespace App\Entity\Core;

use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\Api\Model\Input\Attribute\AttributeVersionRestoreInput;
use App\Api\Model\Output\AttributeVersionOutput;
use App\Api\Processor\AttributeVersionRestoreProcessor;
use App\Api\Provider\AttributeVersionCollectionProvider;
use App\Model\AuditActorTypeEnum;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

/**
 * A change of the values of an attribute of an asset (asset, definition, locale), stored as a
 * delta: the values removed (with their metadata, to recreate them) and the values added. A
 * long text replaced by another one is stored as a text patch going from the new text back to
 * the old one, with the hashes of both texts (see AttributeVersionRecorder).
 *
 * The past state of an attribute is computed by rewinding its versions from its current state
 * (see AttributeHistoryReplayer), so that the oldest versions can be purged.
 */
#[ApiResource(
    shortName: 'attribute-version',
    operations: [
        new GetCollection(
            description: 'The attribute changes of an asset, the last one first',
            parameters: [
                'assetId' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Asset ID (mandatory)',
                    castToArray: false,
                ),
                'definitionId' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Attribute definition ID',
                    castToArray: false,
                ),
                'limit' => new QueryParameter(
                    schema: ['type' => 'integer'],
                    description: 'Number of versions per page (max 100)',
                    castToArray: false,
                ),
                'page' => new QueryParameter(
                    schema: ['type' => 'integer'],
                    castToArray: false,
                ),
            ],
            provider: AttributeVersionCollectionProvider::class,
        ),
        new Post(
            uriTemplate: '/attribute-versions/restore',
            status: 200,
            description: 'Restore previous attribute values: undo versions ("versionIds"), undo an operation ("operationId"), or go back to a date on assets ("date" and "assets")',
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            input: AttributeVersionRestoreInput::class,
            name: 'post_restore',
            processor: AttributeVersionRestoreProcessor::class,
        ),
    ],
    normalizationContext: [
        'groups' => [self::GROUP_READ],
    ],
    output: AttributeVersionOutput::class,
)]
#[ORM\Entity]
#[ORM\Index(name: 'attribute_version_asset_sequence', columns: ['asset_id', 'sequence'])]
#[ORM\Index(name: 'attribute_version_operation', columns: ['operation_id'])]
#[ORM\Index(name: 'attribute_version_workspace_created_at', columns: ['workspace_id', 'created_at'])]
class AttributeVersion extends AbstractUuidEntity
{
    final public const string GROUP_READ = 'attr-version:r';

    #[ORM\ManyToOne(targetEntity: Asset::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?Asset $asset = null;

    #[ORM\ManyToOne(targetEntity: AttributeDefinition::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?AttributeDefinition $definition = null;

    #[ORM\Column(type: UuidType::NAME, nullable: false)]
    private ?UuidInterface $workspaceId = null;

    #[ORM\Column(type: Types::STRING, length: 10, nullable: true)]
    private ?string $locale = null;

    /**
     * The values removed from the attribute, with their metadata (a patched text has a null value).
     *
     * @var list<array<string, mixed>>
     */
    #[ORM\Column(type: Types::JSON, nullable: false)]
    private array $removed = [];

    /**
     * The values added to the attribute.
     *
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON, nullable: false)]
    private array $added = [];

    /**
     * The text patch going from the new text back to the old one.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $patch = null;

    /**
     * The hash of the new text, the one the patch applies to.
     */
    #[ORM\Column(type: Types::STRING, length: 32, nullable: true)]
    private ?string $baseHash = null;

    /**
     * The hash of the old text, the one the patch gives back.
     */
    #[ORM\Column(type: Types::STRING, length: 32, nullable: true)]
    private ?string $resultHash = null;

    /**
     * Microseconds since the epoch: the order of the versions of an attribute, finer than createdAt.
     */
    #[ORM\Column(type: Types::BIGINT, nullable: false)]
    private int $sequence = 0;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: false)]
    private \DateTimeImmutable $createdAt;

    /**
     * The correlation ID of the audit context: the request and its asynchronous effects.
     */
    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    private ?UuidInterface $operationId = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: false, enumType: AuditActorTypeEnum::class)]
    private AuditActorTypeEnum $actorType = AuditActorTypeEnum::System;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $userId = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $userName = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $clientId = null;

    public function __construct(?\DateTimeImmutable $createdAt = null)
    {
        parent::__construct();
        $this->createdAt = $createdAt ?? new \DateTimeImmutable();
    }

    public function getAsset(): Asset
    {
        return $this->asset;
    }

    public function setAsset(Asset $asset): void
    {
        $this->asset = $asset;
    }

    public function getDefinition(): AttributeDefinition
    {
        return $this->definition;
    }

    public function setDefinition(AttributeDefinition $definition): void
    {
        $this->definition = $definition;
    }

    public function getWorkspaceId(): string
    {
        return (string) $this->workspaceId;
    }

    public function setWorkspaceId(string $workspaceId): void
    {
        $this->workspaceId = Uuid::fromString($workspaceId);
    }

    public function getLocale(): ?string
    {
        return $this->locale;
    }

    public function setLocale(?string $locale): void
    {
        $this->locale = null !== $locale && '' !== $locale ? $locale : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function getRemoved(): array
    {
        return $this->removed;
    }

    /**
     * @param list<array<string, mixed>> $removed
     */
    public function setRemoved(array $removed): void
    {
        $this->removed = $removed;
    }

    /**
     * @return list<string>
     */
    public function getAdded(): array
    {
        return $this->added;
    }

    /**
     * @param list<string> $added
     */
    public function setAdded(array $added): void
    {
        $this->added = $added;
    }

    public function getPatch(): ?string
    {
        return $this->patch;
    }

    public function setPatch(?string $patch, ?string $baseHash, ?string $resultHash): void
    {
        $this->patch = $patch;
        $this->baseHash = $baseHash;
        $this->resultHash = $resultHash;
    }

    public function getBaseHash(): ?string
    {
        return $this->baseHash;
    }

    public function getResultHash(): ?string
    {
        return $this->resultHash;
    }

    public function getSequence(): int
    {
        return $this->sequence;
    }

    public function setSequence(int $sequence): void
    {
        $this->sequence = $sequence;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getOperationId(): ?string
    {
        return null !== $this->operationId ? (string) $this->operationId : null;
    }

    public function setOperationId(?string $operationId): void
    {
        $this->operationId = null !== $operationId && Uuid::isValid($operationId) ? Uuid::fromString($operationId) : null;
    }

    public function getActorType(): AuditActorTypeEnum
    {
        return $this->actorType;
    }

    public function setActorType(AuditActorTypeEnum $actorType): void
    {
        $this->actorType = $actorType;
    }

    public function getUserId(): ?string
    {
        return $this->userId;
    }

    public function setUserId(?string $userId): void
    {
        $this->userId = $userId;
    }

    public function getUserName(): ?string
    {
        return $this->userName;
    }

    public function setUserName(?string $userName): void
    {
        $this->userName = $userName;
    }

    public function getClientId(): ?string
    {
        return $this->clientId;
    }

    public function setClientId(?string $clientId): void
    {
        $this->clientId = $clientId;
    }
}
