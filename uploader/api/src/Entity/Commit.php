<?php

declare(strict_types=1);

namespace App\Entity;

use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\AuthBundle\Security\Voter\ScopeVoter;
use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use ApiPlatform\Doctrine\Orm\Filter\ExactFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\Api\Filter\ExactSearchFilter;
use App\Api\Processor\CommitAckProcessor;
use App\Api\Processor\CommitProcessor;
use App\Consumer\Handler\CommitMessage;
use App\Security\ScopeInterface;
use App\Security\Voter\CommitVoter;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    shortName: 'commit',
    operations: [
        new Get(security: 'is_granted("READ", object)'),
        new Post(
            uriTemplate: '/commits/{id}/ack',
            security: 'is_granted("'.CommitVoter::ACK.'", object)',
            throwOnNotFound: true,
            deserialize: false,
            validate: false,
            name: 'ack',
            processor: CommitAckProcessor::class,
        ),
        new Post(
            uriTemplate: '/commit',
            processor: CommitProcessor::class,
        ),
        new GetCollection(
            security: 'is_granted("'.ScopeVoter::PREFIX.ScopeInterface::SCOPE_COMMIT_LIST.'") or is_granted("'.JwtUser::ROLE_ADMIN.'")',
            parameters: [
                'target' => new QueryParameter(
                    filter: ExactSearchFilter::class,
                    property: 'target',
                ),
                'target[]' => new QueryParameter(property: 'target', openApi: false),
                'acknowledged' => new QueryParameter(
                    filter: new ExactFilter(),
                    property: 'acknowledged',
                    schema: ['type' => 'boolean'],
                    castToArray: false,
                    castToNativeType: true,
                ),
            ],
        ),
    ],
    normalizationContext: ['groups' => [self::GROUP_READ]],
    denormalizationContext: ['groups' => [self::GROUP_WRITE]],
    order: [
        'acknowledged' => 'ASC',
        'createdAt' => 'ASC',
    ],
)]
#[ORM\Table(name: 'asset_commit')]
#[ORM\Index(columns: ['token'], name: 'asset_commit_token_idx')]
#[ORM\Entity(repositoryClass: CommitRepository::class)]
class Commit extends AbstractUuidEntity
{
    public const string GROUP_READ = 'commit:r';
    public const string GROUP_WRITE = 'commit:w';

    /**
     * Hard limit of files per commit, whatever the configured one: keeps the SQL "IN" clauses on the files far
     * below the 65 535 parameters allowed by PostgreSQL.
     */
    public const int MAX_FILES = 10_000;
    /**
     * @var Collection<int, Asset>
     */
    #[ORM\OneToMany(mappedBy: 'commit', targetEntity: Asset::class, cascade: ['remove'])]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    private Collection $assets;

    #[ORM\ManyToOne(targetEntity: Target::class)]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    #[Groups(['asset:read', self::GROUP_READ, self::GROUP_WRITE])]
    private ?Target $target = null;

    #[ApiProperty(writable: false)]
    #[Groups(['asset:read', self::GROUP_READ])]
    #[ORM\Column(type: Types::BIGINT, options: ['unsigned' => true])]
    private ?string $totalSize = null;

    /**
     * @var array<string, mixed>
     */
    #[ORM\Column(type: Types::JSON)]
    #[Groups(['asset:read', self::GROUP_READ, self::GROUP_WRITE])]
    private array $formData = [];

    #[ORM\Column(type: Types::STRING, length: 5, nullable: true)]
    #[Groups(['asset:read', self::GROUP_READ])]
    private ?string $formLocale = null;

    /**
     * @var array<string, mixed>
     */
    #[Groups(['asset:read', self::GROUP_READ, self::GROUP_WRITE])]
    #[ORM\Column(type: Types::JSON)]
    private array $options = [];

    #[ORM\Column(type: Types::STRING, length: 255)]
    #[Groups(['asset:read', self::GROUP_READ, self::GROUP_WRITE])]
    private ?string $userId = null;

    #[ApiProperty(writable: false)]
    #[ORM\Column(type: Types::STRING, length: 255)]
    #[Groups([self::GROUP_READ])]
    private ?string $token = null;

    #[ApiProperty(writable: false)]
    #[ORM\Column(type: Types::BOOLEAN)]
    #[Groups(['asset:read', self::GROUP_READ])]
    private bool $acknowledged = false;

    /**
     * If set, this email will be notified when asset consumer acknowledges the commit.
     */
    #[ORM\Column(type: Types::BOOLEAN, nullable: false)]
    #[Groups([self::GROUP_READ, self::GROUP_WRITE])]
    private bool $notify = false;

    #[ORM\Column(type: Types::STRING, length: 5, nullable: true)]
    #[Groups(['asset:read', self::GROUP_READ, self::GROUP_WRITE])]
    private ?string $locale = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    #[Groups(['asset:read', self::GROUP_READ])]
    private ?\DateTimeImmutable $acknowledgedAt = null;

    /**
     * When the target was notified of the commit (see CommitNotifier), null while it has to be.
     */
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    // @phpstan-ignore property.unusedType (written in DQL by CommitRepository, hydrated by Doctrine)
    private ?\DateTimeImmutable $notifyDispatchedAt = null;

    #[ApiProperty]
    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    #[Groups(['asset:read', self::GROUP_READ])]
    private readonly \DateTimeImmutable $createdAt;

    /**
     * The upload link the files were sent through, if any.
     */
    #[ORM\ManyToOne(targetEntity: UploadLink::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?UploadLink $uploadLink = null;

    /**
     * Not mapped.
     *
     * @var array<mixed> the IDs of the assets, as sent until CommitProcessor checks them
     */
    #[Groups([self::GROUP_WRITE])]
    private array $files = [];

    public function __construct()
    {
        parent::__construct();
        $this->assets = new ArrayCollection();
        $this->createdAt = new \DateTimeImmutable();
    }

    #[Groups(['asset:read', self::GROUP_READ])]
    public function getId(): string
    {
        return parent::getId();
    }

    /**
     * @return array<mixed>
     */
    public function getFiles(): array
    {
        return $this->files;
    }

    /**
     * @param array<mixed> $files
     */
    public function setFiles(array $files): void
    {
        $this->files = $files;
    }

    /**
     * @return array<string, mixed>
     */
    public function getFormData(): array
    {
        return $this->formData;
    }

    /**
     * @param array<string, mixed> $formData
     */
    public function setFormData(array $formData): void
    {
        $this->formData = $formData;
    }

    public function getUserId(): string
    {
        return $this->userId;
    }

    public function setUserId(string $userId): void
    {
        $this->userId = $userId;
    }

    public function getToken(): ?string
    {
        return $this->token;
    }

    public function setToken(string $token): void
    {
        $this->token = $token;
    }

    /**
     * @return Collection<int, Asset>
     */
    public function getAssets(): Collection
    {
        return $this->assets;
    }

    public function generateToken(): void
    {
        $this->token = bin2hex(random_bytes(21));
    }

    public function toMessage(): CommitMessage
    {
        return new CommitMessage(
            $this->target->getId(),
            $this->userId,
            $this->files,
            $this->formData,
            $this->notify,
            $this->locale,
            $this->options,
            $this->uploadLink?->getId(),
        );
    }

    public static function fromMessage(CommitMessage $message, EntityManagerInterface $em): self
    {
        $instance = new self();
        $instance->setFiles($message->getFiles());
        /** @var Target $target */
        $target = $em->getReference(Target::class, $message->getTargetId());
        $instance->setTarget($target);
        $instance->setFormData($message->getForm());
        $instance->setUserId($message->getUserId());
        $instance->setNotify($message->isNotify());
        $instance->setLocale($message->getLocale());
        $instance->setOptions($message->getOptions());
        if (null !== $uploadLinkId = $message->getUploadLinkId()) {
            // The link may have been deleted since
            $instance->setUploadLink($em->find(UploadLink::class, $uploadLinkId));
        }

        return $instance;
    }

    public function getCreatedAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function isAcknowledged(): bool
    {
        return $this->acknowledged;
    }

    public function setAcknowledged(bool $acknowledged): void
    {
        if ($acknowledged) {
            $this->acknowledgedAt = new \DateTimeImmutable();
        }
        $this->acknowledged = $acknowledged;
    }

    public function isNotify(): bool
    {
        return $this->notify;
    }

    public function setNotify(bool $notify): void
    {
        $this->notify = $notify;
    }

    public function getLocale(): ?string
    {
        return $this->locale;
    }

    public function setLocale(?string $locale): void
    {
        $this->locale = $locale;
    }

    public function getTotalSize(): int
    {
        return (int) $this->totalSize;
    }

    public function setTotalSize(int $totalSize): void
    {
        $this->totalSize = (string) $totalSize;
    }

    /**
     * @return array<string, mixed>
     */
    public function getOptions(): array
    {
        return $this->options;
    }

    /**
     * @param array<string, mixed> $options
     */
    public function setOptions(array $options): void
    {
        $this->options = $options;
    }

    public function getTarget(): ?Target
    {
        return $this->target;
    }

    public function setTarget(?Target $target): void
    {
        $this->target = $target;
    }

    public function getAcknowledgedAt(): ?\DateTimeImmutable
    {
        return $this->acknowledgedAt;
    }

    public function getNotifyDispatchedAt(): ?\DateTimeImmutable
    {
        return $this->notifyDispatchedAt;
    }

    public function getFormLocale(): ?string
    {
        return $this->formLocale;
    }

    public function setFormLocale(?string $formLocale): void
    {
        $this->formLocale = $formLocale;
    }

    public function getUploadLink(): ?UploadLink
    {
        return $this->uploadLink;
    }

    public function setUploadLink(?UploadLink $uploadLink): void
    {
        $this->uploadLink = $uploadLink;
    }
}
