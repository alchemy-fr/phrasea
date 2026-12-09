<?php

declare(strict_types=1);

namespace App\Entity;

use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\RequestBody;
use App\Api\Processor\AssetAckProcessor;
use App\Api\Processor\CreateAssetProcessor;
use App\Api\Processor\DeleteAssetProcessor;
use App\Security\Voter\AssetVoter;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;

#[ApiResource(
    shortName: 'asset',
    operations: [
        new Get(security: 'is_granted("READ_META", object)'),
        new Delete(
            security: 'is_granted("'.AssetVoter::DELETE.'", object)',
            processor: DeleteAssetProcessor::class,
        ),
        new Post(
            uriTemplate: '/assets/{id}/ack',
            security: 'is_granted("'.AssetVoter::ACK.'", object)',
            throwOnNotFound: true,
            deserialize: false,
            validate: false,
            name: 'post_ack',
            processor: AssetAckProcessor::class,
        ),
        new GetCollection(
            security: 'is_granted("'.JwtUser::ROLE_ADMIN.'")',
            parameters: [
                'acknowledged' => new QueryParameter(
                    filter: new ExactFilter(),
                    property: 'acknowledged',
                    schema: ['type' => 'boolean'],
                    castToArray: false,
                    castToNativeType: true,
                ),
            ],
        ),
        new Post(
            deserialize: false,
            processor: CreateAssetProcessor::class,
            openapi: new OpenApiOperation(
                requestBody: new RequestBody(
                    content: new \ArrayObject([
                        'application/json' => [
                            'examples' => [
                                'Multipart upload' => [
                                    'value' => [
                                        'targetId' => '8ad69673-e1cc-4081-8201-20677e9f9e9c',
                                        'multipart' => [
                                            'uploadId' => '123-456',
                                            'parts' => [
                                                [
                                                    'ETag' => '812d692260ab94dd85a5aa7a6caef68d',
                                                    'PartNumber' => 1,
                                                ],
                                                [
                                                    'ETag' => '4dd85a5aa7a6caef68d812d692260ab9',
                                                    'PartNumber' => 2,
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                            'schema' => [
                                'oneOf' => [
                                    [
                                        'type' => 'object',
                                        'properties' => [
                                            'targetId' => ['type' => 'string'],
                                            'multipart' => [
                                                'type' => 'object',
                                                'properties' => [
                                                    'uploadId' => ['type' => 'string'],
                                                    'parts' => [
                                                        'type' => 'array',
                                                        'items' => [
                                                            'type' => 'object',
                                                            'properties' => [
                                                                'ETag' => ['type' => 'string'],
                                                                'PartNumber' => ['type' => 'integer'],
                                                            ],
                                                        ],
                                                    ],
                                                ],
                                            ],
                                        ],
                                    ],
                                    [
                                        'type' => 'object',
                                        'properties' => [
                                            'targetId' => ['type' => 'string'],
                                            'upload' => [
                                                'type' => 'object',
                                                'properties' => [
                                                    'name' => ['type' => 'string'],
                                                    'type' => ['type' => 'string'],
                                                    'size' => ['type' => 'integer'],
                                                ],
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                        'multipart/form-data' => [
                            'schema' => [
                                'type' => 'object',
                                'properties' => [
                                    'targetId' => ['type' => 'string'],
                                    'file' => [
                                        'type' => 'string',
                                        'format' => 'binary',
                                    ],
                                ],
                            ],
                        ],
                    ]),
                ),
            ),
        ),
    ],
    normalizationContext: [
        'groups' => [self::GROUP_READ],
    ],
    denormalizationContext: [
        'groups' => ['asset:write'],
    ]
)]
#[ORM\Entity(repositoryClass: AssetRepository::class)]
class Asset extends AbstractUuidEntity
{
    public const string GROUP_READ = 'asset:r';
    #[ORM\Column(type: Types::STRING, length: 255)]
    private ?string $path = null;

    /**
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    #[Groups(self::GROUP_READ)]
    private ?array $data = [];

    /**
     * Dynamic signed URL.
     */
    #[ApiProperty]
    #[Groups([self::GROUP_READ])]
    private ?string $url = null;

    #[Groups(self::GROUP_READ)]
    #[ORM\Column(type: Types::BIGINT, options: ['unsigned' => true])]
    private ?string $size = null;

    #[ApiProperty(iris: ['http://schema.org/name'])]
    #[ORM\Column(type: Types::STRING, length: 255)]
    #[Groups(self::GROUP_READ)]
    private ?string $originalName = null;

    #[ApiProperty]
    #[ORM\Column(type: Types::STRING, length: 255)]
    #[Groups(self::GROUP_READ)]
    private ?string $mimeType = null;

    #[ORM\ManyToOne(targetEntity: Target::class)]
    #[ORM\JoinColumn(nullable: false)]
    private ?Target $target = null;

    #[ORM\ManyToOne(targetEntity: Commit::class, inversedBy: 'assets')]
    private ?Commit $commit = null;

    #[ORM\Column(type: Types::BOOLEAN)]
    #[Groups(self::GROUP_READ)]
    private bool $acknowledged = false;

    #[ApiProperty]
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    #[Groups(self::GROUP_READ)]
    private \DateTimeImmutable $createdAt;

    #[ORM\Column(type: Types::STRING, length: 255)]
    private ?string $userId = null;

    /**
     * The upload link the file was sent through, if any.
     */
    #[ORM\ManyToOne(targetEntity: UploadLink::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?UploadLink $uploadLink = null;

    public function __construct()
    {
        parent::__construct();
        $this->createdAt = new \DateTimeImmutable();
    }

    #[Groups(self::GROUP_READ)]
    public function getId(): string
    {
        return parent::getId();
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function setPath(string $path): void
    {
        $this->path = $path;
    }

    public function getSize(): int
    {
        return (int) $this->size;
    }

    public function setSize(string|float|int $size): void
    {
        $this->size = (string) $size;
    }

    public function getOriginalName(): string
    {
        return $this->originalName;
    }

    public function setOriginalName(string $originalName): void
    {
        $this->originalName = $originalName;
    }

    public function getMimeType(): string
    {
        return $this->mimeType;
    }

    public function setMimeType(string $mimeType): void
    {
        $this->mimeType = $mimeType;
    }

    public function isCommitted(): bool
    {
        return null !== $this->commit;
    }

    /**
     * @return array<string, mixed>|null
     */
    #[Groups(self::GROUP_READ)]
    public function getFormData(): ?array
    {
        return $this->commit?->getFormData();
    }

    #[Groups(self::GROUP_READ)]
    public function getFormLocale(): ?string
    {
        return $this->commit?->getFormLocale();
    }

    #[ApiProperty]
    public function getToken(): ?string
    {
        return $this->commit?->getToken();
    }

    public function getCommit(): ?Commit
    {
        return $this->commit;
    }

    public function setCommit(?Commit $commit): void
    {
        $this->commit = $commit;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUserId(): string
    {
        return $this->userId;
    }

    public function setUserId(string $userId): void
    {
        $this->userId = $userId;
    }

    public function getUrl(): ?string
    {
        return $this->url;
    }

    public function setUrl(?string $url): void
    {
        $this->url = $url;
    }

    public function isAcknowledged(): bool
    {
        return $this->acknowledged;
    }

    public function setAcknowledged(bool $acknowledged): void
    {
        $this->acknowledged = $acknowledged;
    }

    public function getTarget(): ?Target
    {
        return $this->target;
    }

    public function setTarget(?Target $target): void
    {
        $this->target = $target;
    }

    /**
     * @return array<string, mixed>
     */
    public function getData(): array
    {
        return $this->data ?? [];
    }

    /**
     * @param array<string, mixed>|null $data
     */
    public function setData(?array $data): void
    {
        $this->data = $data;
    }

    public function getUploadLink(): ?UploadLink
    {
        return $this->uploadLink;
    }

    public function setUploadLink(?UploadLink $uploadLink): void
    {
        $this->uploadLink = $uploadLink;
    }

    /**
     * Whether the file was sent through an upload link, on behalf of the creator of the link.
     */
    #[Groups(self::GROUP_READ)]
    public function isFromUploadLink(): bool
    {
        return null !== $this->uploadLink || null !== $this->commit?->getUploadLink();
    }
}
