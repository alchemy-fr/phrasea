<?php

declare(strict_types=1);

namespace App\Entity;

use Alchemy\AclBundle\AclObjectInterface;
use Alchemy\AuthBundle\Security\JwtUser;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Doctrine\Orm\Filter\SortFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use ApiPlatform\OpenApi\Model\Operation as OpenApiOperation;
use ApiPlatform\OpenApi\Model\Parameter as OpenApiParameter;
use ApiPlatform\OpenApi\Model\Response as OpenApiResponse;
use App\Api\Processor\SortAssetsProcessor;
use App\Api\Provider\PublicationProvider;
use App\Api\Provider\PublicationSlugAvailabilityProvider;
use App\Entity\Traits\CapabilitiesTrait;
use App\Entity\Traits\ClientAnnotationsTrait;
use App\Filter\PublicationFilter;
use App\Model\LayoutOptions;
use App\Model\MapOptions;
use App\Security\Voter\PublicationVoter;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Serializer\Attribute\MaxDepth;
use Symfony\Component\Serializer\Attribute\SerializedName;
use Symfony\Component\Validator\Constraints as Assert;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

#[ApiResource(
    operations: [
        new Get(
            uriTemplate: '/publications/{id}',
            uriVariables: [
                'id',
            ],
            security: 'is_granted("'.PublicationVoter::READ.'", object)',
            name: self::GET_PUBLICATION_ROUTE_NAME,
            provider: PublicationProvider::class,
        ),
        new Patch(security: 'is_granted("'.PublicationVoter::EDIT.'", object)'),
        new Delete(security: 'is_granted("'.PublicationVoter::DELETE.'", object)'),
        new Post(
            uriTemplate: '/publications/{id}/sort-assets',
            security: 'is_granted("'.PublicationVoter::EDIT.'", object)',
            throwOnNotFound: true,
            deserialize: false,
            validate: false,
            processor: SortAssetsProcessor::class,
        ),
        new GetCollection(
            normalizationContext: [
                'groups' => [self::GROUP_INDEX],
            ],
            parameters: [
                'order[title]' => new QueryParameter(filter: new SortFilter(), property: 'title', castToArray: false),
                'order[createdAt]' => new QueryParameter(filter: new SortFilter(), property: 'createdAt', castToArray: false),
                'flatten' => new QueryParameter(
                    filter: PublicationFilter::class,
                    property: 'flatten',
                    // Applies the "root publications only" default
                    default: false,
                ),
                'parentId' => new QueryParameter(filter: PublicationFilter::class, property: 'parentId'),
                'profileId' => new QueryParameter(filter: PublicationFilter::class, property: 'profileId'),
                'mine' => new QueryParameter(filter: PublicationFilter::class, property: 'mine'),
                'editable' => new QueryParameter(filter: PublicationFilter::class, property: 'editable'),
                'expired' => new QueryParameter(filter: PublicationFilter::class, property: 'expired'),
                'empty' => new QueryParameter(filter: PublicationFilter::class, property: 'empty'),
                'disabled' => new QueryParameter(filter: PublicationFilter::class, property: 'disabled'),
                'title' => new QueryParameter(
                    filter: new PartialSearchFilter(),
                    property: 'title',
                    schema: ['type' => 'string'],
                    castToArray: false,
                ),
                'description' => new QueryParameter(
                    filter: new PartialSearchFilter(),
                    property: 'description',
                    schema: ['type' => 'string'],
                    castToArray: false,
                ),
                'query' => new QueryParameter(
                    filter: new PartialSearchFilter(),
                    property: 'title',
                    schema: ['type' => 'string'],
                    description: 'Search query on the title',
                    castToArray: false,
                ),
            ],
        ),
        new Post(
            securityPostDenormalize: 'is_granted("'.PublicationVoter::CREATE.'", object)'
        ),
        new GetCollection(
            uriTemplate: '/publications/slug-availability/{slug}',
            uriVariables: [],
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            output: false,
            provider: PublicationSlugAvailabilityProvider::class,
            openapi: new OpenApiOperation(
                responses: [
                    '200' => new OpenApiResponse(
                        content: new \ArrayObject([
                            'application/json' => [
                                'schema' => ['type' => 'boolean'],
                            ],
                        ]),
                    ),
                ],
                summary: 'Check whether a slug is available or not.',
                description: 'Check whether a slug is available or not. Requires the right to create publications.',
                parameters: [
                    new OpenApiParameter(
                        name: 'slug',
                        in: 'path',
                        description: 'The slug to verify',
                        required: true,
                    ),
                ],
            ),
            paginationEnabled: false,
            normalizationContext: [
                'groups' => [self::GROUP_INDEX],
            ],
        ),
    ],
    normalizationContext: [
        'groups' => [self::GROUP_INDEX, self::GROUP_READ],
    ],
    denormalizationContext: [
        'deep_object_to_populate' => true,
        'groups' => [self::GROUP_WRITE],
    ],
    order: ['title' => 'ASC']
)]
#[ORM\Entity]
class Publication implements AclObjectInterface, \Stringable
{
    use CapabilitiesTrait;
    use ClientAnnotationsTrait;

    final public const string GET_PUBLICATION_ROUTE_NAME = 'get_publication';

    private const string GROUP_PREFIX = 'publication:';
    final public const string GROUP_READ = self::GROUP_PREFIX.'r';
    final public const string GROUP_WRITE = self::GROUP_PREFIX.'w';
    final public const string GROUP_ADMIN_READ = 'admin:'.self::GROUP_READ;
    final public const string GROUP_ADMIN_WRITE = 'admin:'.self::GROUP_WRITE;
    final public const string GROUP_INDEX = self::GROUP_PREFIX.'i';

    final public const null SECURITY_METHOD_NONE = null;
    final public const string SECURITY_METHOD_PASSWORD = 'password';
    final public const string SECURITY_METHOD_AUTHENTICATION = 'authentication';

    #[ApiProperty(identifier: true)]
    #[Groups(['_', self::GROUP_INDEX, self::GROUP_READ, Asset::GROUP_READ, PublicationShare::GROUP_PUBLIC])]
    #[ORM\Id]
    #[ORM\Column(type: UuidType::NAME, unique: true)]
    private string $id;

    #[ORM\Column(type: Types::STRING, length: 255)]
    #[Groups([self::GROUP_INDEX, self::GROUP_READ, self::GROUP_WRITE, PublicationShare::GROUP_PUBLIC])]
    #[Assert\Length(max: 255)]
    private ?string $title = null;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    #[Groups([self::GROUP_INDEX, self::GROUP_READ, self::GROUP_WRITE])]
    private ?string $description = null;

    /**
     * @var array<string, mixed>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    #[Groups([self::GROUP_INDEX, self::GROUP_READ, self::GROUP_WRITE])]
    private ?array $translations = null;

    /**
     * @var Collection<int, Asset>
     */
    #[Groups([self::GROUP_READ])]
    #[MaxDepth(1)]
    #[ORM\OneToMany(mappedBy: 'publication', targetEntity: Asset::class, cascade: ['remove'])]
    #[ORM\OrderBy(['position' => 'ASC', 'createdAt' => 'ASC'])]
    private Collection $assets;

    #[ORM\ManyToOne(targetEntity: PublicationProfile::class, inversedBy: 'publications')]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    private ?PublicationProfile $profile = null;

    #[ORM\ManyToOne(targetEntity: Asset::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    private ?Asset $package = null;

    #[ORM\ManyToOne(targetEntity: Asset::class)]
    #[ORM\JoinColumn(onDelete: 'SET NULL')]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE, self::GROUP_INDEX])]
    private ?Asset $cover = null;

    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    private ?string $packageUrl = null;

    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    private ?string $archiveDownloadUrl = null;

    #[ORM\Column(type: Types::STRING, nullable: true)]
    #[Groups([self::GROUP_ADMIN_READ, self::GROUP_ADMIN_WRITE])]
    private ?string $ownerId = null;

    #[Groups(['_', self::GROUP_INDEX, Asset::GROUP_READ])]
    private bool $authorized = false;

    /**
     * Password identifier for the current publication branch.
     */
    #[Groups(['_', self::GROUP_INDEX, Asset::GROUP_READ])]
    private ?string $securityContainerId = null;

    #[Groups(['_', self::GROUP_INDEX, Asset::GROUP_READ])]
    private ?string $authorizationError = null;

    // Written as an IRI only: a nested document would be denormalized into the parent itself,
    // which the security of the operation never votes on (it sees the publication of the request).
    #[ApiProperty(writableLink: false)]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    #[MaxDepth(1)]
    #[ORM\ManyToOne(targetEntity: Publication::class, inversedBy: 'children')]
    #[ORM\JoinColumn(nullable: true)]
    private ?Publication $parent = null;

    /**
     * @var Collection<int, Publication>
     */
    #[ORM\JoinTable(name: 'publication_children')]
    #[ORM\JoinColumn(name: 'parent_id', referencedColumnName: 'id')]
    #[ORM\InverseJoinColumn(name: 'child_id', referencedColumnName: 'id')]
    #[ORM\OneToMany(targetEntity: Publication::class, mappedBy: 'parent', cascade: ['remove'])]
    #[ORM\OrderBy(['title' => 'ASC'])]
    private Collection $children;

    /**
     * The children the reader may see, set at serialization: the managed $children stays whole
     * (cascade remove, cache invalidation).
     *
     * @var list<Publication>|null
     */
    private ?array $visibleChildren = null;

    /**
     * @var Collection<int, PublicationShare>
     */
    #[ORM\OneToMany(targetEntity: PublicationShare::class, mappedBy: 'publication', cascade: ['remove'])]
    private Collection $shares; // @phpstan-ignore property.onlyWritten (read by Doctrine, to cascade the removal of the publication to its shares)

    #[ORM\Embedded(class: PublicationConfig::class)]
    #[Groups([self::GROUP_INDEX, self::GROUP_ADMIN_READ, self::GROUP_WRITE])]
    private PublicationConfig $config;

    /**
     * URL slug.
     */
    #[Groups(['_', self::GROUP_INDEX, self::GROUP_WRITE, PublicationShare::GROUP_PUBLIC])]
    #[ORM\Column(type: Types::STRING, length: 100, unique: true, nullable: true)]
    #[Assert\Length(max: 100)]
    protected ?string $slug = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Groups([self::GROUP_READ])]
    private ?\DateTimeImmutable $date = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    #[Groups([self::GROUP_READ])]
    private \DateTimeImmutable $createdAt;

    #[ApiProperty(writable: false)]
    #[Groups([self::GROUP_READ, Asset::GROUP_READ])]
    private ?string $cssLink = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $archivePath = null;

    #[ORM\Column(type: Types::STRING, length: 32, nullable: true)]
    private ?string $archiveHash = null;

    public function __construct()
    {
        $this->createdAt = new \DateTimeImmutable();
        $this->assets = new ArrayCollection();
        $this->children = new ArrayCollection();
        $this->shares = new ArrayCollection();
        $this->config = new PublicationConfig();
        $this->id = Uuid::uuid4()->toString();
    }

    public function getId(): string
    {
        return $this->id;
    }

    /**
     * @return Collection<int, Asset>
     */
    public function getAssets(): Collection
    {
        return $this->assets;
    }

    public function getTitle(): ?string
    {
        return $this->title;
    }

    public function setTitle(string $title): void
    {
        $this->title = $title;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    #[Groups([self::GROUP_INDEX, Asset::GROUP_READ])]
    public function isEnabled(): bool
    {
        if ($this->profile && null === $this->config->getEnabled()) {
            return true === $this->profile->getConfig()->getEnabled();
        }

        return true === $this->config->getEnabled();
    }

    #[Groups([self::GROUP_INDEX])]
    public function isPubliclyListed(): bool
    {
        if ($this->profile && null === $this->config->isPubliclyListed()) {
            return true === $this->profile->getConfig()->isPubliclyListed();
        }

        return true === $this->config->isPubliclyListed();
    }

    #[Groups([self::GROUP_READ])]
    public function getLayout(): string
    {
        return $this->config->getLayout() ?? ($this->profile && $this->profile->getConfig()->getLayout() ? $this->profile->getConfig()->getLayout() : 'grid');
    }

    #[Groups([self::GROUP_ADMIN_READ])]
    public function getCss(): ?string
    {
        $css = [];
        if ($this->config->getCss()) {
            $css[] = $this->config->getCss();
        }
        if ($this->profile && $this->profile->getConfig()->getCss()) {
            $css[] = $this->profile->getConfig()->getCss();
        }

        if (!empty($css)) {
            return implode("\n", $css);
        }

        return null;
    }

    public function getCssLink(): ?string
    {
        return $this->cssLink;
    }

    public function setCssLink(?string $cssLink): void
    {
        $this->cssLink = $cssLink;
    }

    #[Groups([self::GROUP_READ, Asset::GROUP_READ])]
    public function getTheme(): ?string
    {
        return $this->config->getTheme() ?? $this->profile?->getConfig()->getTheme();
    }

    /**
     * Whether anyone may read the publication, given the security method it inherits.
     */
    public function isPublic(): bool
    {
        return self::SECURITY_METHOD_NONE === $this->getSecurityContainer()->getSecurityMethod();
    }

    #[Groups(['_', self::GROUP_INDEX, Asset::GROUP_READ])]
    public function getSecurityMethod(): ?string
    {
        return $this->config->getSecurityMethod() ?? $this->profile?->getConfig()->getSecurityMethod();
    }

    /**
     * @return array<string, mixed>
     */
    #[Groups([self::GROUP_ADMIN_READ])]
    public function getSecurityOptions(): array
    {
        return $this->getSecurityConfig()?->getSecurityOptions() ?? [];
    }

    /**
     * The configuration holding the security options of this publication: its
     * own, else the one of its profile.
     */
    public function getSecurityConfig(): ?PublicationConfig
    {
        if ($this->config->hasSecurityOptions()) {
            return $this->config;
        }

        return $this->profile?->getConfig();
    }

    public function getDescription(): ?string
    {
        return $this->description;
    }

    public function setDescription(?string $description): void
    {
        $this->description = $description;
    }

    public function getPackage(): ?Asset
    {
        return $this->package;
    }

    public function setPackage(?Asset $package): void
    {
        $this->package = $package;
    }

    public function getPackageUrl(): ?string
    {
        return $this->packageUrl;
    }

    public function setPackageUrl(?string $packageUrl): void
    {
        $this->packageUrl = $packageUrl;
    }

    public function getArchiveDownloadUrl(): ?string
    {
        return $this->archiveDownloadUrl;
    }

    public function setArchiveDownloadUrl(?string $archiveDownloadUrl): void
    {
        $this->archiveDownloadUrl = $archiveDownloadUrl;
    }

    public function getSlug(): ?string
    {
        return $this->slug;
    }

    public function setSlug(?string $slug): void
    {
        $this->slug = $slug;
    }

    public function __toString(): string
    {
        return $this->title ?? $this->getId();
    }

    public function getSecurityContainer(): self
    {
        if (self::SECURITY_METHOD_NONE !== $this->getSecurityMethod()) {
            return $this;
        }

        return $this->parent ? $this->parent->getSecurityContainer() : $this;
    }

    public function isAuthorized(): bool
    {
        return $this->authorized;
    }

    public function setAuthorized(bool $authorized): void
    {
        $this->authorized = $authorized;
    }

    public function getSecurityContainerId(): ?string
    {
        return $this->securityContainerId;
    }

    public function setSecurityContainerId(?string $securityContainerId): void
    {
        $this->securityContainerId = $securityContainerId;
    }

    public function getAuthorizationError(): ?string
    {
        return $this->authorizationError;
    }

    public function setAuthorizationError(?string $authorizationError): void
    {
        $this->authorizationError = $authorizationError;
    }

    /**
     * @return Collection<int, Publication>
     */
    public function getChildren(): Collection
    {
        return $this->children;
    }

    /**
     * @param list<Publication> $visibleChildren
     */
    public function setVisibleChildren(array $visibleChildren): void
    {
        $this->visibleChildren = $visibleChildren;
    }

    /**
     * @return list<Publication>
     */
    #[Groups([self::GROUP_READ])]
    #[MaxDepth(1)]
    #[SerializedName('children')]
    public function getVisibleChildren(): array
    {
        return $this->visibleChildren ?? [];
    }

    #[Groups([self::GROUP_INDEX])]
    public function getChildrenCount(): int
    {
        return null !== $this->visibleChildren ? count($this->visibleChildren) : $this->children->count();
    }

    public function getParent(): ?self
    {
        return $this->parent;
    }

    #[Groups([self::GROUP_READ])]
    public function getParentId(): ?string
    {
        return $this->parent?->getId();
    }

    #[Groups([self::GROUP_READ])]
    public function getRootPublication(): ?self
    {
        $parent = $this;
        while ($parent->parent) {
            $parent = $parent->parent;
        }

        return $parent !== $this ? $parent : null;
    }

    public function setParent(?self $parent): void
    {
        $this->parent = $parent;
    }

    public function addChild(self $child): void
    {
        $child->setParent($this);
        $this->children->add($child);
    }

    public function getOwnerId(): ?string
    {
        return $this->ownerId;
    }

    public function setOwnerId(?string $ownerId): void
    {
        $this->ownerId = $ownerId;
    }

    public function getConfig(): PublicationConfig
    {
        return $this->config;
    }

    public function setConfig(PublicationConfig $config): void
    {
        $this->config = $config;
    }

    public function getProfile(): ?PublicationProfile
    {
        return $this->profile;
    }

    public function setProfile(?PublicationProfile $profile): void
    {
        $this->profile = $profile;
    }

    #[Groups([self::GROUP_READ, Asset::GROUP_READ])]
    public function getTerms(): TermsConfig
    {
        if ($this->profile) {
            return $this->profile->getConfig()->getTerms()->mergeWith($this->config->getTerms());
        }

        return $this->config->getTerms();
    }

    #[Groups([self::GROUP_READ, Asset::GROUP_READ])]
    public function getDownloadTerms(): TermsConfig
    {
        if ($this->profile) {
            return $this->profile->getConfig()->getDownloadTerms()->mergeWith($this->config->getDownloadTerms());
        }

        return $this->config->getDownloadTerms();
    }

    #[Groups([self::GROUP_READ, Asset::GROUP_READ])]
    public function isDownloadViaEmail(): bool
    {
        if (null !== $this->config->getDownloadViaEmail()) {
            return $this->config->getDownloadViaEmail();
        }

        if ($this->profile) {
            return $this->profile->getConfig()->getDownloadViaEmail() ?? false;
        }

        return false;
    }

    #[Groups([self::GROUP_READ, Asset::GROUP_READ])]
    public function isDownloadEnabled(): bool
    {
        if (null !== $this->config->getDownloadEnabled()) {
            return $this->config->getDownloadEnabled();
        }

        if ($this->profile) {
            return $this->profile->getConfig()->getDownloadEnabled() ?? false;
        }

        return false;
    }

    #[Groups([self::GROUP_READ])]
    public function isIncludeDownloadTermsInArchive(): bool
    {
        if (null !== $this->config->getIncludeDownloadTermsInArchive()) {
            return $this->config->getIncludeDownloadTermsInArchive();
        }

        if ($this->profile) {
            return $this->profile->getConfig()->getIncludeDownloadTermsInArchive() ?? false;
        }

        return false;
    }

    public function getCover(): ?Asset
    {
        if (null === $this->cover) {
            return $this->assets[0];
        }

        return $this->cover;
    }

    public function setCover(?Asset $cover): void
    {
        $this->cover = $cover;
    }

    /**
     * Enabled and within its dates, as are all its ancestors: a publication hidden
     * hides its whole branch.
     */
    public function isVisible(?\DateTimeImmutable $now = null): bool
    {
        $now ??= new \DateTimeImmutable();

        return $this->isEnabled()
            && (null === $this->getBeginsAt() || $this->getBeginsAt() < $now)
            && (null === $this->getExpiresAt() || $this->getExpiresAt() > $now)
            && (null === $this->parent || $this->parent->isVisible($now));
    }

    /**
     * The earliest expiration of the publication and of its ancestors.
     */
    public function getVisibleUntil(): ?\DateTimeImmutable
    {
        $visibleUntil = $this->getExpiresAt();
        $parentVisibleUntil = $this->parent?->getVisibleUntil();
        if (null === $visibleUntil || (null !== $parentVisibleUntil && $parentVisibleUntil < $visibleUntil)) {
            return $parentVisibleUntil;
        }

        return $visibleUntil;
    }

    public function getBeginsAt(): ?\DateTimeImmutable
    {
        if (null !== $this->config->getBeginsAt()) {
            return $this->config->getBeginsAt();
        }

        return $this->profile?->getConfig()->getBeginsAt();
    }

    public function getExpiresAt(): ?\DateTimeImmutable
    {
        if (null !== $this->config->getExpiresAt()) {
            return $this->config->getExpiresAt();
        }

        return $this->profile?->getConfig()->getExpiresAt();
    }

    public function getDate(): ?\DateTimeImmutable
    {
        return $this->date;
    }

    public function setDate(?\DateTimeImmutable $date): void
    {
        $this->date = $date;
    }

    #[Groups([self::GROUP_READ])]
    public function getMapOptions(): MapOptions
    {
        if ($this->profile) {
            return $this->profile->getConfig()->getMapOptions()->mergeWith($this->config->getMapOptions());
        }

        return $this->config->getMapOptions();
    }

    #[Groups([self::GROUP_READ])]
    public function getLayoutOptions(): LayoutOptions
    {
        if ($this->profile) {
            return $this->profile->getConfig()->getLayoutOptions()->mergeWith($this->config->getLayoutOptions());
        }

        return $this->config->getLayoutOptions();
    }

    public function getAclOwnerId(): string
    {
        return $this->getOwnerId() ?? '';
    }

    public function getArchivePath(): ?string
    {
        return $this->archivePath;
    }

    public function setArchivePath(?string $archivePath): void
    {
        $this->archivePath = $archivePath;
    }

    public function getArchiveHash(): ?string
    {
        return $this->archiveHash;
    }

    public function setArchiveHash(?string $archiveHash): void
    {
        $this->archiveHash = $archiveHash;
    }

    /**
     * @see https://github.com/doctrine/orm/issues/7944
     */
    public function __sleep()
    {
        return [];
    }

    #[Assert\Callback]
    public function validateNoParentRecursion(ExecutionContextInterface $context, mixed $payload): void
    {
        if ($this->hasRecursiveParent()) {
            $context
                ->buildViolation('Publication has circular parenthood')
                ->atPath('parent')
                ->addViolation();
        }
    }

    private function hasRecursiveParent(): bool
    {
        $parents = [];
        $p = $this;
        while ($p) {
            if (isset($parents[$p->getId()])) {
                return true;
            }
            $parents[$p->getId()] = true;
            $p = $p->getParent();
        }

        return false;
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
}
