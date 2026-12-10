<?php

declare(strict_types=1);

namespace App\Entity;

use Alchemy\AuthBundle\Security\JwtUser;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Link;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\RequestBody;
use App\Api\Processor\CreateAssetProcessor;
use App\Api\Processor\DeleteAssetsByAssetIdProcessor;
use App\Api\Provider\AssetBySlugProvider;
use App\Entity\Traits\ClientAnnotationsTrait;
use App\Entity\Traits\WaveformTrait;
use App\Repository\AssetRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ORM\Table]
#[ORM\Index(columns: ['asset_id'], name: 'assetId')]
#[ORM\Entity(repositoryClass: AssetRepository::class)]
#[ApiResource(
    operations: [
        new Get(
            // No security here because normalizer will hide data if publication is not authorized
            name: self::GET_ASSET_ROUTE_NAME,
        ),
        new Delete(
            security: 'is_granted("DELETE", object)'
        ),
        new Get(
            uriTemplate: '/publications/{publicationSlug}/assets/{assetSlug}',
            uriVariables: [
                'publicationSlug' => new Link(fromClass: Publication::class, identifiers: ['slug']),
                'assetSlug' => new Link(fromClass: Asset::class, identifiers: ['slug']),
            ],
            provider: AssetBySlugProvider::class,
        ),
        new Patch(
            security: 'is_granted("EDIT", object)',
            denormalizationContext: [
                'groups' => [self::GROUP_WRITE],
            ],
        ),
        new Delete(
            uriTemplate: '/assets/delete-by-asset-id/{assetId}',
            uriVariables: [],
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            openapi: new OpenApiOperation(
                summary: 'Delete all assets by the given assetId',
                description: 'Delete all assets by the given assetId',
            ),
            read: false,
            processor: DeleteAssetsByAssetIdProcessor::class,
        ),
        new Post(
            openapi: new OpenApiOperation(
                requestBody: new RequestBody(
                    content: new \ArrayObject([
                        'application/json' => [
                            'examples' => [
                                'Multipart upload' => [
                                    'value' => [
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
                                        'title' => 'My first asset',
                                        'description' => 'My asset was uploaded to S3 first, then created in expose.',
                                        'lat' => 48.8,
                                        'lng' => 2.42,
                                    ],
                                ],
                                'Create asset, then upload to S3' => [
                                    'value' => [
                                        'upload' => [
                                            'name' => 'foo.jpg',
                                            'type' => 'image/jpeg',
                                            'size' => 42,
                                        ],
                                        'title' => 'My first asset',
                                        'description' => 'Here we create asset with file info, then Expose returns a signed upload URL to push the data.',
                                    ],
                                ],
                            ],
                            'schema' => [
                                'anyOf' => [
                                    ['$ref' => '#/components/schemas/Asset'],
                                    [
                                        'oneOf' => [
                                            [
                                                'type' => 'object',
                                                'properties' => [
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
                            ],
                        ],
                        'multipart/form-data' => [
                            'schema' => [
                                'anyOf' => [
                                    ['$ref' => '#/components/schemas/Asset'],
                                    [
                                        'type' => 'object',
                                        'properties' => [
                                            'file' => [
                                                'type' => 'string',
                                                'format' => 'binary',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ]),
                ),
            ),
            deserialize: false,
            processor: CreateAssetProcessor::class,
        ),
        new GetCollection(
            security: 'is_granted("ROLE_ADMIN")',
            parameters: [
                'order[title]' => new QueryParameter(filter: new SortFilter(), property: 'title', castToArray: false),
                'order[position]' => new QueryParameter(filter: new SortFilter(), property: 'position', castToArray: false),
                'order[createdAt]' => new QueryParameter(filter: new SortFilter(), property: 'createdAt', castToArray: false),
            ],
        ),
    ],
    normalizationContext: [
        'groups' => [self::GROUP_READ],
    ],
)]
#[ApiResource(
    uriTemplate: '/publications/{id}/assets.{_format}',
    shortName: 'asset',
    operations: [
        new GetCollection(
            parameters: [
                'order[title]' => new QueryParameter(filter: new SortFilter(), property: 'title', castToArray: false),
                'order[position]' => new QueryParameter(filter: new SortFilter(), property: 'position', castToArray: false),
                'order[createdAt]' => new QueryParameter(filter: new SortFilter(), property: 'createdAt', castToArray: false),
            ],
        ),
        new Post(
            // The processor resolves the publication itself; without this, API Platform
            // "reads" the item through the publication link and fails with a
            // NonUniqueResultException as soon as the publication holds several assets.
            read: false,
            openapi: new OpenApiOperation(
                requestBody: new RequestBody(
                    content: new \ArrayObject([
                        'application/json' => [
                            'examples' => [
                                'Multipart upload' => [
                                    'value' => [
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
                                        'title' => 'My first asset',
                                        'description' => 'My asset was uploaded to S3 first, then created in expose.',
                                        'lat' => 48.8,
                                        'lng' => 2.42,
                                    ],
                                ],
                                'Create asset, then upload to S3' => [
                                    'value' => [
                                        'upload' => [
                                            'name' => 'foo.jpg',
                                            'type' => 'image/jpeg',
                                            'size' => 42,
                                        ],
                                        'title' => 'My first asset',
                                        'description' => 'Here we create asset with file info, then Expose returns a signed upload URL to push the data.',
                                    ],
                                ],
                            ],
                            'schema' => [
                                'anyOf' => [
                                    ['$ref' => '#/components/schemas/Asset'],
                                    [
                                        'oneOf' => [
                                            [
                                                'type' => 'object',
                                                'properties' => [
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
                            ],
                        ],
                        'multipart/form-data' => [
                            'schema' => [
                                'anyOf' => [
                                    ['$ref' => '#/components/schemas/Asset'],
                                    [
                                        'type' => 'object',
                                        'properties' => [
                                            'file' => [
                                                'type' => 'string',
                                                'format' => 'binary',
                                            ],
                                        ],
                                    ],
                                ],
                            ],
                        ],
                    ]),
                ),
            ),
            deserialize: false,
            processor: CreateAssetProcessor::class,
        ),
    ],
    uriVariables: [
        'id' => new Link(
            toProperty: 'publication',
            fromClass: Publication::class,
            identifiers: ['id'],
            security: 'is_granted("READ_DETAILS", publication) or is_granted("EDIT", publication)',
        ),
    ],
    normalizationContext: [
        'groups' => [self::GROUP_READ],
    ],
)]
class Asset implements MediaInterface, \Stringable
{
    use ClientAnnotationsTrait;
    use WaveformTrait;

    final public const string GET_ASSET_ROUTE_NAME = 'get_asset';
    final public const string GET_WEBVTT_ROUTE_NAME = 'asset_webvtt';
    final public const string GROUP_READ = 'asset:r';
    final public const string GROUP_WRITE = 'asset:w';
    final public const string GROUP_ADMIN_READ = 'admin:'.self::GROUP_READ;

    #[ApiProperty(identifier: true)]
    #[Groups(['_', self::GROUP_READ, Publication::GROUP_READ])]
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private UuidInterface $id;

    #[Groups([Publication::GROUP_READ, self::GROUP_READ])]
    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    private ?string $assetId = null;

    #[Groups([Publication::GROUP_READ, self::GROUP_READ, self::GROUP_WRITE])]
    #[ORM\Column(type: Types::STRING, length: 100, nullable: true)]
    #[Assert\Length(max: 100)]
    private ?string $trackingId = null;

    #[ORM\Column(type: Types::STRING, length: 255)]
    private ?string $path = null;

    #[Groups([self::GROUP_READ, Publication::GROUP_READ])]
    #[ORM\Column(type: Types::BIGINT, options: ['unsigned' => true])]
    private ?string $size = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    #[Groups([self::GROUP_READ, Publication::GROUP_READ, self::GROUP_WRITE])]
    #[Assert\Length(max: 255)]
    private ?string $title = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Groups([self::GROUP_READ, Publication::GROUP_READ, self::GROUP_WRITE])]
    private ?string $description = null;

    /**
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    #[Groups([self::GROUP_READ, Publication::GROUP_READ, self::GROUP_WRITE])]
    private ?array $translations = null;

    #[ORM\Column(type: Types::STRING, length: 255)]
    #[Groups([self::GROUP_READ, Publication::GROUP_READ])]
    private ?string $originalName = null;

    #[ORM\Column(type: Types::STRING, length: 255)]
    #[Groups([self::GROUP_READ, Publication::GROUP_READ, Publication::GROUP_INDEX])]
    private ?string $mimeType = null;

    #[ORM\Column(type: Types::STRING, nullable: true)]
    #[Groups([Publication::GROUP_ADMIN_READ])]
    private ?string $ownerId = null;

    /**
     * Direct access to asset.
     */
    #[Groups([Publication::GROUP_READ, self::GROUP_READ, self::GROUP_WRITE])]
    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    #[Assert\Length(max: 255)]
    protected ?string $slug = null;

    #[ORM\Column(type: Types::SMALLINT, options: ['default' => 0])]
    #[Groups([self::GROUP_WRITE])]
    protected int $position = 0;

    #[ORM\ManyToOne(targetEntity: Publication::class, inversedBy: 'assets')]
    #[ORM\JoinColumn(nullable: false)]
    #[Groups(['_', self::GROUP_READ])]
    private ?Publication $publication = null;

    /**
     * @var Collection<int, SubDefinition>
     */
    #[Groups([self::GROUP_READ, Publication::GROUP_READ])]
    #[ORM\OneToMany(mappedBy: 'asset', targetEntity: SubDefinition::class, cascade: ['remove'])]
    private Collection $subDefinitions;

    /**
     * Location latitude.
     */
    #[ORM\Column(type: Types::FLOAT, nullable: true)]
    #[Groups([self::GROUP_READ, Publication::GROUP_READ, self::GROUP_WRITE])]
    private ?float $lat = null;

    /**
     * Location longitude.
     */
    #[ORM\Column(type: Types::FLOAT, nullable: true)]
    #[Groups([self::GROUP_READ, Publication::GROUP_READ, self::GROUP_WRITE])]
    private ?float $lng = null;

    /**
     * The subtitle tracks, by ID.
     *
     * @var array<string, array<string, mixed>>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    #[Groups([Asset::GROUP_ADMIN_READ, self::GROUP_WRITE])]
    #[Assert\All([
        new Assert\Collection(
            fields: [
                'label' => [
                    new Assert\NotBlank(),
                    new Assert\Length(min: 2, max: 100),
                ],
                'locale' => [
                    new Assert\Optional(),
                    new Assert\Length(min: 2, max: 10),
                ],
                'id' => [
                    new Assert\NotBlank(),
                    new Assert\Length(min: 10, max: 36),
                ],
                'content' => [
                    new Assert\NotBlank(),
                ],
                'kind' => [
                    new Assert\Optional(),
                ],
            ],
        ),
    ])]
    private ?array $webVTT = null;

    /**
     * @var list<array{locale: string, label: string, url: string, id: string, kind: string}>|null
     */
    #[ApiProperty(writable: false)]
    #[Groups([self::GROUP_READ, Publication::GROUP_READ])]
    private ?array $webVTTLinks = null;

    /**
     * Location altitude.
     */
    #[ORM\Column(type: Types::FLOAT, nullable: true)]
    #[Groups([self::GROUP_READ, Publication::GROUP_READ, self::GROUP_WRITE])]
    private ?float $altitude = null;

    #[ApiProperty(writable: false)]
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    #[Groups([self::GROUP_READ])]
    private ?\DateTimeImmutable $createdAt = null;

    #[ApiProperty(writable: false)]
    #[Groups([self::GROUP_READ, Publication::GROUP_READ])]
    private ?string $url = null;

    #[ApiProperty(writable: false)]
    #[Groups([self::GROUP_READ, Publication::GROUP_READ, Publication::GROUP_INDEX])]
    private ?string $downloadUrl = null;

    #[ApiProperty(writable: false)]
    #[Groups([self::GROUP_READ, Publication::GROUP_READ, Publication::GROUP_INDEX])]
    private ?string $thumbUrl = null;

    #[ApiProperty(writable: false)]
    #[Groups([self::GROUP_READ, Publication::GROUP_READ, Publication::GROUP_INDEX])]
    private ?string $thumbType = null;

    #[ApiProperty(writable: false)]
    #[Groups([self::GROUP_READ, Publication::GROUP_READ, Publication::GROUP_INDEX])]
    private ?string $previewUrl = null;

    #[ApiProperty(writable: false)]
    #[Groups([self::GROUP_READ, Publication::GROUP_READ, Publication::GROUP_INDEX])]
    private ?string $previewType = null;

    #[ApiProperty(writable: false)]
    #[Groups([self::GROUP_READ, Publication::GROUP_READ, Publication::GROUP_INDEX])]
    private ?int $previewSize = null;

    /**
     * The waveform of the preview, when it is an audio file (see WaveformTrait).
     *
     * @var array{duration: int|float, peaks: list<int|float>}|null
     */
    #[ApiProperty(writable: false)]
    #[Groups([self::GROUP_READ, Publication::GROUP_READ])]
    private ?array $previewWaveform = null;

    #[ApiProperty(writable: false)]
    #[Groups([self::GROUP_READ, Publication::GROUP_READ, Publication::GROUP_INDEX])]
    private ?string $posterUrl = null;

    #[ApiProperty(writable: false)]
    #[Groups([self::GROUP_READ])]
    private ?string $uploadURL = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->subDefinitions = new ArrayCollection();
        $this->id = Uuid::uuid4();
    }

    public function getId(): string
    {
        return $this->id->__toString();
    }

    public function getAssetId(): ?string
    {
        return $this->assetId;
    }

    public function setAssetId(?string $assetId): void
    {
        $this->assetId = $assetId;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(?string $title): void
    {
        $this->title = $title;
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): void
    {
        $this->description = $description;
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

    public function setSize(int $size): void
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

    public function getPublication(): Publication
    {
        return $this->publication;
    }

    public function setPublication(?Publication $publication): void
    {
        $this->publication = $publication;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function getUrl(): ?string
    {
        return $this->url;
    }

    public function setUrl(?string $url): void
    {
        $this->url = $url;
    }

    public function getThumbUrl(): ?string
    {
        return $this->thumbUrl;
    }

    public function setThumbUrl(?string $thumbUrl): void
    {
        $this->thumbUrl = $thumbUrl;
    }

    public function getThumbType(): ?string
    {
        return $this->thumbType;
    }

    public function setThumbType(?string $thumbType): void
    {
        $this->thumbType = $thumbType;
    }

    public function getPreviewUrl(): ?string
    {
        return $this->previewUrl;
    }

    public function setPreviewUrl(?string $previewUrl): void
    {
        $this->previewUrl = $previewUrl;
    }

    public function getPreviewType(): ?string
    {
        return $this->previewType;
    }

    public function setPreviewType(?string $previewType): void
    {
        $this->previewType = $previewType;
    }

    public function getPreviewSize(): ?int
    {
        return $this->previewSize;
    }

    public function setPreviewSize(?int $previewSize): void
    {
        $this->previewSize = $previewSize;
    }

    /**
     * @return array{duration: int|float, peaks: list<int|float>}|null
     */
    public function getPreviewWaveform(): ?array
    {
        return $this->previewWaveform;
    }

    /**
     * @param array{duration: int|float, peaks: list<int|float>}|null $previewWaveform
     */
    public function setPreviewWaveform(?array $previewWaveform): void
    {
        $this->previewWaveform = $previewWaveform;
    }

    public function getPosterUrl(): ?string
    {
        return $this->posterUrl;
    }

    public function setPosterUrl(?string $posterUrl): void
    {
        $this->posterUrl = $posterUrl;
    }

    public function getDownloadUrl(): ?string
    {
        return $this->downloadUrl;
    }

    public function setDownloadUrl(?string $downloadUrl): void
    {
        $this->downloadUrl = $downloadUrl;
    }

    /**
     * @return Collection<int, SubDefinition>
     */
    public function getSubDefinitions(): Collection
    {
        return $this->subDefinitions;
    }

    public function getPreviewDefinition(): ?SubDefinition
    {
        foreach ($this->getSubDefinitions() as $subDefinition) {
            if (SubDefinition::PREVIEW === $subDefinition->getName()) {
                return $subDefinition;
            }
        }

        return null;
    }

    public function getPosterDefinition(): ?SubDefinition
    {
        foreach ($this->getSubDefinitions() as $subDefinition) {
            if (SubDefinition::POSTER === $subDefinition->getName()) {
                return $subDefinition;
            }
        }

        return null;
    }

    public function setPreviewDefinition(?SubDefinition $previewDefinition): void
    {
        $previewDefinition->setName(SubDefinition::PREVIEW);
        $previewDefinition->setAsset($this);
    }

    public function setPosterDefinition(?SubDefinition $posterDefinition): void
    {
        $posterDefinition->setName(SubDefinition::POSTER);
        $posterDefinition->setAsset($this);
    }

    public function getThumbnailDefinition(): ?SubDefinition
    {
        foreach ($this->getSubDefinitions() as $subDefinition) {
            if (SubDefinition::THUMBNAIL === $subDefinition->getName()) {
                return $subDefinition;
            }
        }

        return null;
    }

    public function setThumbnailDefinition(?SubDefinition $thumbnailDefinition): void
    {
        $thumbnailDefinition->setName(SubDefinition::THUMBNAIL);
        $thumbnailDefinition->setAsset($this);
    }

    public function getOwnerId(): ?string
    {
        return $this->ownerId;
    }

    public function setOwnerId(?string $ownerId): void
    {
        $this->ownerId = $ownerId;
    }

    public function getLat(): ?float
    {
        return $this->lat;
    }

    public function setLat(?float $lat): void
    {
        $this->lat = $lat;
    }

    public function getLng(): ?float
    {
        return $this->lng;
    }

    public function setLng(?float $lng): void
    {
        $this->lng = $lng;
    }

    public function getAltitude(): ?float
    {
        return $this->altitude;
    }

    public function setAltitude(?float $altitude): void
    {
        $this->altitude = $altitude;
    }

    public function getGeoPoint(): ?string
    {
        return $this->lat ? sprintf('[%.4f, %.4f]', $this->lat, $this->lng) : null;
    }

    /**
     * @return list<array<string, mixed>>|null
     */
    public function getWebVTT(): ?array
    {
        if (null === $this->webVTT) {
            return null;
        }

        return array_values($this->webVTT);
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getWebVTTById(string $id): ?array
    {
        return $this->webVTT[$id] ?? null;
    }

    /**
     * @param array<array<string, mixed>>|null $webVTT
     */
    public function setWebVTT(?array $webVTT): void
    {
        $newValues = array_map(function (array $wv): array {
            if (!isset($wv['id'])) {
                $wv['id'] = Uuid::uuid4()->toString();
            }

            return $wv;
        }, $webVTT);

        $this->webVTT = [];
        foreach ($newValues as $v) {
            $this->webVTT[$v['id']] = $v;
        }
    }

    /**
     * @return list<array{locale: string, label: string, url: string, id: string, kind: string}>|null
     */
    public function getWebVTTLinks(): ?array
    {
        return $this->webVTTLinks;
    }

    /**
     * @param list<array{locale: string, label: string, url: string, id: string, kind: string}>|null $webVTTLinks
     */
    public function setWebVTTLinks(?array $webVTTLinks): void
    {
        $this->webVTTLinks = $webVTTLinks;
    }

    public function getUploadURL(): ?string
    {
        return $this->uploadURL;
    }

    public function setUploadURL(?string $uploadURL): void
    {
        $this->uploadURL = $uploadURL;
    }

    public function __toString(): string
    {
        return $this->getId().($this->title ? '-'.$this->title : '');
    }

    public function getPosition(): int
    {
        return $this->position;
    }

    public function setPosition(int $position): void
    {
        $this->position = $position;
    }

    public function getSlug(): ?string
    {
        return $this->slug;
    }

    public function setSlug(?string $slug): void
    {
        $this->slug = $slug;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getTranslations(): ?array
    {
        return $this->translations;
    }

    /**
     * @param array<string, mixed>|null $translations
     */
    public function setTranslations(?array $translations): void
    {
        $this->translations = $translations;
    }

    public function getTrackingId(): ?string
    {
        return $this->trackingId;
    }

    public function setTrackingId(?string $trackingId): void
    {
        $this->trackingId = $trackingId;
    }
}
