<?php

declare(strict_types=1);

namespace App\Entity\Core;

use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use Alchemy\CoreBundle\Entity\Traits\CreatedAtTrait;
use Alchemy\CoreBundle\Entity\Traits\UpdatedAtTrait;
use Alchemy\CoreBundle\Util\PasswordUtil;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use App\Api\Model\Output\ShareAlternateUrlOutput;
use App\Api\Model\Output\ShareAttachmentOutput;
use App\Api\Model\Output\ShareTermsOutput;
use App\Api\Processor\ShareProcessor;
use App\Api\Processor\ShareUnlockProcessor;
use App\Api\Provider\ShareAttachmentProvider;
use App\Api\Provider\ShareCollectionProvider;
use App\Api\Provider\ShareReadProvider;
use App\Api\Provider\ShareRenditionProvider;
use App\Audit\AuditableInterface;
use App\Audit\AuditIgnore;
use App\Entity\Traits\OwnerIdTrait;
use App\Listener\OwnerPersistableInterface;
use App\Repository\Core\ShareRepository;
use App\Security\Voter\AbstractVoter;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection as DoctrineCollection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\UuidInterface;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\String\ByteString;

#[ApiResource(
    shortName: 'share',
    operations: [
        new Get(
            uriTemplate: '/shares/{id}/public',
            normalizationContext: [
                'groups' => [
                    self::GROUP_PUBLIC_READ,
                ],
            ],
            // READ is checked by the provider, which tells a missing password apart
            name: ShareReadProvider::PUBLIC_OPERATION,
            provider: ShareReadProvider::class,
        ),
        new Post(
            uriTemplate: '/s/{id}/unlock',
            input: false,
            deserialize: false,
            validate: false,
            throwOnNotFound: true,
            name: 'share_unlock',
            processor: ShareUnlockProcessor::class,
            extraProperties: [
                '_api_disable_swagger_provider' => true,
            ],
        ),
        new Get(
            uriTemplate: '/s/{id}/a/{asset}/r/{rendition}',
            uriVariables: [
                'id' => 'id',
                'asset' => 'asset',
                'rendition' => 'rendition',
            ],
            normalizationContext: [
                'groups' => [
                    self::GROUP_PUBLIC_READ,
                ],
            ],
            name: ShareRenditionProvider::DISPLAY_OPERATION,
            provider: ShareRenditionProvider::class,
            extraProperties: [
                '_api_disable_swagger_provider' => true,
            ],
        ),
        new Get(
            uriTemplate: '/s/{id}/a/{asset}/r/{rendition}/download',
            openapi: new OpenApiOperation(
                summary: 'Downloads a rendition of a shared asset',
                description: 'The link given as `downloadUrl` in the `alternateUrls` of the share, with the `token` of the share, or a temporary `jwt` for a share protected by a password (404 otherwise). Logs the download in the audit log, then redirects (302) to the file served as an attachment, or answers `{"url": "…"}` when JSON is asked first (`Accept: application/json`).',
            ),
            uriVariables: [
                'id' => 'id',
                'asset' => 'asset',
                'rendition' => 'rendition',
            ],
            normalizationContext: [
                'groups' => [
                    self::GROUP_PUBLIC_READ,
                ],
            ],
            name: ShareRenditionProvider::DOWNLOAD_OPERATION,
            provider: ShareRenditionProvider::class,
            extraProperties: [
                '_api_disable_swagger_provider' => true,
            ],
        ),
        new Get(
            uriTemplate: '/s/{id}/a/{attachment}',
            uriVariables: [
                'id' => 'id',
                'attachment' => 'attachment',
            ],
            normalizationContext: [
                'groups' => [
                    self::GROUP_PUBLIC_READ,
                ],
            ],
            name: 'share_public_attachment',
            provider: ShareAttachmentProvider::class,
            extraProperties: [
                '_api_disable_swagger_provider' => true,
            ],
        ),
        new Get(
            security: 'is_granted("'.AbstractVoter::READ.'", object)',
            provider: ShareReadProvider::class,
        ),
        new Patch(
            security: 'is_granted("'.AbstractVoter::EDIT.'", object)',
            provider: ShareReadProvider::class,
            processor: ShareProcessor::class,
        ),
        new Delete(
            security: 'is_granted("'.AbstractVoter::DELETE.'", object)'
        ),
        new GetCollection(
            provider: ShareCollectionProvider::class,
            parameters: [
                'assetId' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Asset ID (mandatory)',
                    castToArray: false,
                ),
            ],
        ),
        new Post(
            securityPostDenormalize: 'is_granted("'.AbstractVoter::CREATE.'", object)',
            validate: false,
            provider: ShareReadProvider::class,
            processor: ShareProcessor::class,
        ),
    ],
    normalizationContext: [
        'groups' => [self::GROUP_READ],
    ],
    denormalizationContext: [
        'groups' => [self::GROUP_WRITE],
    ],
)]
#[ORM\Entity(repositoryClass: ShareRepository::class)]
class Share extends AbstractUuidEntity implements AuditableInterface, OwnerPersistableInterface
{
    use CreatedAtTrait;
    use UpdatedAtTrait;
    use OwnerIdTrait;

    final public const int OBJECT_INDEX = 23;
    final public const string GROUP_READ = 'share:read';
    final public const string GROUP_PUBLIC_READ = 'share:public';
    final public const string GROUP_WRITE = 'share:write';

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    private ?string $name = null;

    #[ORM\Column(type: Types::BOOLEAN, nullable: false)]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    private bool $enabled = true;

    /**
     * @var DoctrineCollection<int, Asset>
     */
    #[ORM\ManyToMany(targetEntity: Asset::class)]
    #[ORM\JoinTable(name: 'share_asset')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(onDelete: 'CASCADE')]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    private DoctrineCollection $assets;

    /**
     * The renditions the link delivers, as rendition definitions. Empty: every
     * rendition of a public policy, unless $renditionsRestricted. A selected
     * definition of a private policy is only delivered when granted (see
     * $grantedRenditionDefinitions and ShareReadProvider::isRenditionShared()).
     *
     * @var DoctrineCollection<int, RenditionDefinition>
     */
    #[ORM\ManyToMany(targetEntity: RenditionDefinition::class)]
    #[ORM\JoinTable(name: 'share_rendition_definition')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(onDelete: 'CASCADE')]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    private DoctrineCollection $renditionDefinitions;

    /**
     * Whether the link only delivers its $renditionDefinitions. Set by their
     * adder and remover, never by the database: the selection may lose its
     * definitions to an ON DELETE CASCADE, the link then delivers less, never
     * every rendition.
     */
    #[ORM\Column(type: Types::BOOLEAN, nullable: false, options: ['default' => false])]
    #[Groups([self::GROUP_READ])]
    private bool $renditionsRestricted = false;

    /**
     * The selected definitions of a private policy the link delivers: granted
     * when a user allowed to share them added them to the selection, kept when
     * that right is withdrawn afterwards. A definition selected while its policy
     * was public is not granted: the link stops delivering it once the policy
     * turns private.
     *
     * @var DoctrineCollection<int, RenditionDefinition>
     */
    #[ORM\ManyToMany(targetEntity: RenditionDefinition::class)]
    #[ORM\JoinTable(name: 'share_granted_rendition_definition')]
    #[ORM\JoinColumn(onDelete: 'CASCADE')]
    #[ORM\InverseJoinColumn(onDelete: 'CASCADE')]
    private DoctrineCollection $grantedRenditionDefinitions;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    protected ?\DateTimeImmutable $startsAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    protected ?\DateTimeImmutable $expiresAt = null;

    #[ORM\Column(type: Types::STRING, length: 64, nullable: false)]
    #[Groups([self::GROUP_READ])]
    #[AuditIgnore(mask: true)]
    private ?string $token = null;

    /**
     * @var array<string, mixed>
     */
    #[ORM\Column(type: Types::JSON, nullable: false)]
    private array $config = [];

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    #[AuditIgnore(mask: true)]
    private ?string $passwordHash = null;

    /**
     * The password in clear text, while it is being set: only for the
     * validation of its length, never stored.
     */
    private ?string $plainPassword = null;

    /**
     * @var ShareAlternateUrlOutput[]
     */
    #[Groups([self::GROUP_PUBLIC_READ, self::GROUP_READ])]
    public array $alternateUrls = [];

    /**
     * @var ShareAttachmentOutput[]
     */
    #[Groups([self::GROUP_PUBLIC_READ, self::GROUP_READ])]
    public array $attachments = [];

    #[Groups([self::GROUP_PUBLIC_READ, self::GROUP_READ])]
    public ?ShareTermsOutput $terms = null;

    #[Groups([self::GROUP_PUBLIC_READ, self::GROUP_READ])]
    public ?string $logo = null;

    public function __construct(UuidInterface|string|null $id = null)
    {
        parent::__construct($id);
        $this->token = ByteString::fromRandom(64)->toString();
        $this->assets = new ArrayCollection();
        $this->renditionDefinitions = new ArrayCollection();
        $this->grantedRenditionDefinitions = new ArrayCollection();
    }

    /**
     * @return DoctrineCollection<int, Asset>
     */
    public function getAssets(): DoctrineCollection
    {
        return $this->assets;
    }

    public function addAsset(Asset $asset): void
    {
        if (!$this->assets->contains($asset)) {
            $this->assets->add($asset);
        }
    }

    public function removeAsset(Asset $asset): void
    {
        $this->assets->removeElement($asset);
    }

    /**
     * @return Asset[]
     */
    public function getAssetsList(): array
    {
        return $this->assets->getValues();
    }

    /**
     * The assets a share link may still deliver: trashed or quarantined
     * assets stay attached to the share, but are no longer served.
     *
     * @return Asset[]
     */
    #[Groups([self::GROUP_PUBLIC_READ])]
    #[SerializedName('assets')]
    public function getDeliverableAssets(): array
    {
        return array_values(array_filter(
            $this->assets->getValues(),
            fn (Asset $asset): bool => !$asset->isDeleted() && AssetStatusEnum::Accepted === $asset->getStatus(),
        ));
    }

    /**
     * @return DoctrineCollection<int, RenditionDefinition>
     */
    public function getRenditionDefinitions(): DoctrineCollection
    {
        return $this->renditionDefinitions;
    }

    public function addRenditionDefinition(RenditionDefinition $definition): void
    {
        if (!$this->renditionDefinitions->contains($definition)) {
            $this->renditionDefinitions->add($definition);
        }
        $this->renditionsRestricted = true;
    }

    public function removeRenditionDefinition(RenditionDefinition $definition): void
    {
        $this->renditionDefinitions->removeElement($definition);
        $this->renditionsRestricted = !$this->renditionDefinitions->isEmpty();
        $this->revokeRenditionDefinition($definition);
    }

    public function isRenditionsRestricted(): bool
    {
        return $this->renditionsRestricted;
    }

    /**
     * Whether the selection of the link lets the renditions of this definition
     * through: it narrows the renditions down, and only a granted definition
     * (see isRenditionDefinitionGranted()) opens a non-public policy.
     */
    public function isRenditionDefinitionShared(RenditionDefinition $definition): bool
    {
        return !$this->renditionsRestricted || $this->renditionDefinitions->contains($definition);
    }

    /**
     * @return DoctrineCollection<int, RenditionDefinition>
     */
    public function getGrantedRenditionDefinitions(): DoctrineCollection
    {
        return $this->grantedRenditionDefinitions;
    }

    public function grantRenditionDefinition(RenditionDefinition $definition): void
    {
        if (!$this->grantedRenditionDefinitions->contains($definition)) {
            $this->grantedRenditionDefinitions->add($definition);
        }
    }

    public function revokeRenditionDefinition(RenditionDefinition $definition): void
    {
        $this->grantedRenditionDefinitions->removeElement($definition);
    }

    public function isRenditionDefinitionGranted(RenditionDefinition $definition): bool
    {
        return $this->grantedRenditionDefinitions->contains($definition);
    }

    public function getWorkspace(): ?Workspace
    {
        $first = $this->assets->first();

        return $first instanceof Asset ? $first->getWorkspace() : null;
    }

    public function getStartsAt(): ?\DateTimeImmutable
    {
        return $this->startsAt;
    }

    public function setStartsAt(?\DateTimeImmutable $startsAt): void
    {
        $this->startsAt = $startsAt;
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        return $this->expiresAt;
    }

    public function setExpiresAt(?\DateTimeImmutable $expiresAt): void
    {
        $this->expiresAt = $expiresAt;
    }

    public function getToken(): ?string
    {
        return $this->token;
    }

    public function setToken(?string $token): void
    {
        $this->token = $token;
    }

    /**
     * @return array<string, mixed>
     */
    public function getConfig(): array
    {
        return $this->config;
    }

    /**
     * @param array<string, mixed> $config
     */
    public function setConfig(array $config): void
    {
        $this->config = $config;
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
     * Sets a new password, hashed; null or an empty string removes it.
     */
    #[Groups([self::GROUP_WRITE])]
    public function setPassword(?string $password): void
    {
        if (null === $password || '' === $password) {
            $this->passwordHash = null;
            $this->plainPassword = null;

            return;
        }

        $this->passwordHash = PasswordUtil::hash($password);
        $this->plainPassword = $password;
    }

    public function getPlainPassword(): ?string
    {
        return $this->plainPassword;
    }

    /**
     * Read as "hasPassword": a "hasPassword()" method would be the accessor of
     * a "password" property for the serializer.
     */
    #[Groups([self::GROUP_READ])]
    public function getHasPassword(): bool
    {
        return null !== $this->passwordHash;
    }

    public function getPasswordHash(): ?string
    {
        return $this->passwordHash;
    }

    public function isPasswordValid(string $password): bool
    {
        return null !== $this->passwordHash && password_verify($password, $this->passwordHash);
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
    }
}
