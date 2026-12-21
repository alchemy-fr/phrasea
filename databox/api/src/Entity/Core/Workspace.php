<?php

declare(strict_types=1);

namespace App\Entity\Core;

use Alchemy\AclBundle\AclObjectInterface;
use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use Alchemy\CoreBundle\Entity\Traits\CreatedAtTrait;
use Alchemy\CoreBundle\Entity\Traits\UpdatedAtTrait;
use Alchemy\TrackBundle\LoggableChangeSetInterface;
use ApiPlatform\Doctrine\Orm\Filter\PartialSearchFilter;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\Api\Filter\InIdsFilter;
use App\Api\Filter\TranslatedTextSearchFilter;
use App\Api\Model\Input\WorkspaceInput;
use App\Api\Model\Output\WorkspaceOutput;
use App\Api\Processor\DeleteWorkspaceLogoProcessor;
use App\Api\Processor\DeleteWorkspaceTermsPdfProcessor;
use App\Api\Processor\FlushWorkspaceProcessor;
use App\Api\Processor\InputMapperProcessor;
use App\Api\Processor\RetryRetryableJobsProcessor;
use App\Api\Processor\SignWorkspaceTermsProcessor;
use App\Api\Processor\UploadWorkspaceLogoProcessor;
use App\Api\Processor\UploadWorkspaceTermsPdfProcessor;
use App\Api\Provider\WorkspaceBySlugProvider;
use App\Audit\AuditableInterface;
use App\Doctrine\Listener\SoftDeleteableInterface;
use App\Entity\Traits\DeletedAtTrait;
use App\Entity\Traits\OwnerIdTrait;
use App\Entity\Traits\TranslationsTrait;
use App\Entity\WithOwnerIdInterface;
use App\Repository\Core\WorkspaceRepository;
use App\Security\Voter\AbstractVoter;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection as DoctrineCollection;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Gedmo\Mapping\Annotation as Gedmo;
use Symfony\Bridge\Doctrine\Validator\Constraints\UniqueEntity;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    shortName: 'workspace',
    operations: [
        new Get(
            security: 'is_granted("READ_NO_TERMS", object)'
        ),
        new Patch(
            extraProperties: [InputMapperProcessor::ENTITY_SECURITY => 'is_granted("EDIT", object)'],
            processor: InputMapperProcessor::class,
        ),
        new Delete(security: 'is_granted("DELETE", object)'),
        new Post(
            uriTemplate: '/workspaces/{id}/flush',
            throwOnNotFound: true,
            security: 'is_granted("EDIT", object)',
            input: false,
            processor: FlushWorkspaceProcessor::class,
            name: 'flush'
        ),
        new Post(
            uriTemplate: '/workspaces/{id}/workflows/retry-retryable-jobs',
            status: 202,
            throwOnNotFound: true,
            security: 'is_granted("EDIT", object)',
            input: false,
            processor: RetryRetryableJobsProcessor::class,
            name: 'retry_retryable_jobs'
        ),
        new Post(
            uriTemplate: '/workspaces/{id}/terms/sign',
            throwOnNotFound: true,
            security: 'is_granted("READ_NO_TERMS", object)',
            input: false,
            processor: SignWorkspaceTermsProcessor::class,
            name: 'sign_terms'
        ),
        new Post(
            uriTemplate: '/workspaces/{id}/terms',
            security: 'is_granted("EDIT", object)',
            input: false,
            throwOnNotFound: true,
            processor: UploadWorkspaceTermsPdfProcessor::class,
            name: 'upload_terms_pdf'
        ),
        new Delete(
            uriTemplate: '/workspaces/{id}/terms',
            security: 'is_granted("EDIT", object)',
            processor: DeleteWorkspaceTermsPdfProcessor::class,
            name: 'delete_terms_pdf'
        ),
        new Post(
            uriTemplate: '/workspaces/{id}/logo',
            security: 'is_granted("EDIT", object)',
            input: false,
            throwOnNotFound: true,
            processor: UploadWorkspaceLogoProcessor::class,
            name: 'upload_logo'
        ),
        new Delete(
            uriTemplate: '/workspaces/{id}/logo',
            security: 'is_granted("EDIT", object)',
            processor: DeleteWorkspaceLogoProcessor::class,
            name: 'delete_logo'
        ),
        new GetCollection(
            order: ['name' => 'ASC', 'id' => 'ASC'],
            normalizationContext: [
                'groups' => [self::GROUP_LIST],
            ],
            parameters: [
                'name' => new QueryParameter(
                    filter: new PartialSearchFilter(),
                    property: 'name',
                    schema: ['type' => 'string'],
                    castToArray: false,
                    hydra: false,
                ),
                'query' => new QueryParameter(
                    filter: new TranslatedTextSearchFilter(),
                    properties: ['name'],
                    schema: ['type' => 'string'],
                    description: 'Contains match on the name or any translation of the name',
                    castToArray: false,
                    hydra: false,
                ),
                'ids' => new QueryParameter(
                    filter: InIdsFilter::class,
                    property: 'id',
                    hydra: false,
                ),
            ],
        ),
        new Get(
            uriTemplate: '/workspaces-by-slug/{slug}',
            uriVariables: [
                'slug' => 'slug',
            ],
            security: 'is_granted("READ_NO_TERMS", object)',
            provider: WorkspaceBySlugProvider::class,
            name: 'get_by_slug'
        ),
        new Post(
            extraProperties: [InputMapperProcessor::ENTITY_SECURITY => 'is_granted("'.AbstractVoter::CREATE.'", object)'],
            processor: InputMapperProcessor::class,
        ),
    ],
    normalizationContext: [
        'groups' => [self::GROUP_LIST, self::GROUP_READ],
    ],
    input: WorkspaceInput::class,
    output: WorkspaceOutput::class,
)]
#[ORM\Entity(repositoryClass: WorkspaceRepository::class)]
#[ORM\Index(fields: ['public'], name: 'public_idx')]
#[Gedmo\SoftDeleteable(fieldName: 'deletedAt', hardDelete: false)]
#[UniqueEntity(fields: [
    'slug',
], message: 'Slug is already taken')]
class Workspace extends AbstractUuidEntity implements AuditableInterface, SoftDeleteableInterface, AclObjectInterface, WithOwnerIdInterface, \Stringable, LoggableChangeSetInterface
{
    use CreatedAtTrait;
    use UpdatedAtTrait;
    use OwnerIdTrait;
    use DeletedAtTrait;
    use TranslationsTrait;
    final public const int OBJECT_INDEX = 3;
    final public const string OBJECT_TYPE = 'workspace';

    final public const string GROUP_READ = 'workspace:r';
    final public const string GROUP_LIST = 'workspace:i';

    private const int CONFIG_DEFAULT_TRASH_RETENTION_DELAY = 30;
    private const string CONFIG_TRASH_RETENTION_DELAY = 'trashRetentionDelay';
    private const string CONFIG_ASSET_DEFAULT_STATUS = 'assetDefaultStatus';
    private const string CONFIG_FILE_ANALYSIS_REQUIRED = 'fileAnalysisRequired';
    private const string CONFIG_ATTACH_TERMS_TO_EXPORTS = 'attachTermsToExports';
    private const string CONFIG_EXPORT_FILE_NAME_TEMPLATE = 'exportFileNameTemplate';
    private const string CONFIG_DISCUSSION = 'discussion';
    private const string CONFIG_ATTRIBUTE_HISTORY_ENABLED = 'attributeHistoryEnabled';
    private const string CONFIG_ATTRIBUTE_HISTORY_RETENTION_DELAY = 'attributeHistoryRetentionDelay';

    final public const string TR_FIELD_NAME = 'name';

    #[ORM\Column(type: Types::STRING, length: 255, nullable: false)]
    #[Assert\NotBlank]
    private ?string $name = null;

    #[ORM\Column(type: Types::STRING, length: 50, unique: true, nullable: false)]
    #[Assert\NotBlank]
    #[Assert\Length(min: 2, max: 50)]
    #[Assert\Regex(
        pattern: '/^[a-z0-9][a-z0-9-]*[a-z0-9]$/',
        message: 'Invalid slug {{ value }}. Should match: my-workspace01'
    )]
    private ?string $slug = null;

    #[ORM\Column(type: Types::BOOLEAN, nullable: false)]
    private bool $public = false;

    /**
     * @var array<string, mixed>
     */
    #[ORM\Column(type: Types::JSON, nullable: false)]
    private array $config = [];

    /**
     * @var list<string>
     */
    #[ORM\Column(type: Types::JSON, nullable: false)]
    #[Assert\All([
        new Assert\NotBlank(),
        new Assert\Regex(
            pattern: '#^[a-z]{2}(_[A-Z]{2})?$#',
            message: 'Invalid locale format, must match "fr" or "fr_FR"'
        ),
    ])]
    private array $enabledLocales = ['en'];

    /**
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: false)]
    private ?array $localeFallbacks = ['en'];

    /**
     * @var DoctrineCollection<int, Collection>|null
     */
    #[ORM\OneToMany(mappedBy: 'workspace', targetEntity: Collection::class)]
    protected ?DoctrineCollection $collections = null;

    /**
     * @var DoctrineCollection<int, RenditionPolicy>|null
     */
    #[ORM\OneToMany(mappedBy: 'workspace', targetEntity: RenditionPolicy::class)]
    protected ?DoctrineCollection $renditionPolicies = null;

    /**
     * @var DoctrineCollection<int, RenditionDefinition>|null
     */
    #[ORM\OneToMany(mappedBy: 'workspace', targetEntity: RenditionDefinition::class)]
    protected ?DoctrineCollection $renditionDefinitions = null;

    /**
     * @var DoctrineCollection<int, AttributeDefinition>|null
     */
    #[ORM\OneToMany(mappedBy: 'workspace', targetEntity: AttributeDefinition::class)]
    protected ?DoctrineCollection $attributeDefinitions = null;

    /**
     * @var DoctrineCollection<int, File>|null
     */
    #[ORM\OneToMany(mappedBy: 'workspace', targetEntity: File::class)]
    protected ?DoctrineCollection $files = null;

    #[ORM\OneToOne(targetEntity: ImageSet::class, cascade: ['persist', 'remove'], orphanRemoval: true)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?ImageSet $logo = null;

    public function __construct()
    {
        parent::__construct();
        $this->collections = new ArrayCollection();
        $this->renditionPolicies = new ArrayCollection();
        $this->renditionDefinitions = new ArrayCollection();
        $this->attributeDefinitions = new ArrayCollection();
        $this->files = new ArrayCollection();
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): void
    {
        $this->name = $name;
    }

    /**
     * @return DoctrineCollection<int, Collection>
     */
    public function getCollections(): DoctrineCollection
    {
        return $this->collections;
    }

    public function __toString(): string
    {
        return $this->getName();
    }

    #[ApiProperty(readable: false, writable: false)]
    public function getAclOwnerId(): string
    {
        return $this->getOwnerId() ?? '';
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

    public function getTrashRetentionDelay(): int
    {
        return $this->config[self::CONFIG_TRASH_RETENTION_DELAY] ?? self::CONFIG_DEFAULT_TRASH_RETENTION_DELAY;
    }

    public function setTrashRetentionDelay(int $days): void
    {
        $this->config[self::CONFIG_TRASH_RETENTION_DELAY] = $days;
    }

    /**
     * Whether the attribute changes of its assets are versioned (see AttributeVersion).
     */
    public function isAttributeHistoryEnabled(): bool
    {
        return $this->config[self::CONFIG_ATTRIBUTE_HISTORY_ENABLED] ?? true;
    }

    public function setAttributeHistoryEnabled(bool $enabled): void
    {
        if ($enabled) {
            unset($this->config[self::CONFIG_ATTRIBUTE_HISTORY_ENABLED]);

            return;
        }

        $this->config[self::CONFIG_ATTRIBUTE_HISTORY_ENABLED] = false;
    }

    /**
     * The number of days the attribute versions are kept, 0 for no limit.
     */
    public function getAttributeHistoryRetentionDelay(): int
    {
        return $this->config[self::CONFIG_ATTRIBUTE_HISTORY_RETENTION_DELAY] ?? 0;
    }

    public function setAttributeHistoryRetentionDelay(int $days): void
    {
        if (0 === $days) {
            unset($this->config[self::CONFIG_ATTRIBUTE_HISTORY_RETENTION_DELAY]);

            return;
        }

        $this->config[self::CONFIG_ATTRIBUTE_HISTORY_RETENTION_DELAY] = $days;
    }

    public function setAssetDefaultStatus(?AssetStatusEnum $status): void
    {
        if (AssetStatusEnum::Accepted === $status) {
            unset($this->config[self::CONFIG_ASSET_DEFAULT_STATUS]);

            return;
        }

        $this->config[self::CONFIG_ASSET_DEFAULT_STATUS] = $status->value;
    }

    public function getAssetDefaultStatus(): AssetStatusEnum
    {
        if (isset($this->config[self::CONFIG_ASSET_DEFAULT_STATUS])) {
            return AssetStatusEnum::tryFrom($this->config[self::CONFIG_ASSET_DEFAULT_STATUS]) ?? AssetStatusEnum::Accepted;
        }

        return AssetStatusEnum::Accepted;
    }

    public function getDiscussionMode(): DiscussionModeEnum
    {
        if (isset($this->config[self::CONFIG_DISCUSSION])) {
            return DiscussionModeEnum::tryFrom($this->config[self::CONFIG_DISCUSSION]) ?? DiscussionModeEnum::Open;
        }

        return DiscussionModeEnum::Open;
    }

    public function setDiscussionMode(?DiscussionModeEnum $mode): void
    {
        if (null === $mode || DiscussionModeEnum::Open === $mode) {
            unset($this->config[self::CONFIG_DISCUSSION]);

            return;
        }

        $this->config[self::CONFIG_DISCUSSION] = $mode->value;
    }

    public function isFileAnalysisRequired(): bool
    {
        return $this->config[self::CONFIG_FILE_ANALYSIS_REQUIRED] ?? false;
    }

    public function setFileAnalysisRequired(?bool $required): void
    {
        if (false === $required) {
            unset($this->config[self::CONFIG_FILE_ANALYSIS_REQUIRED]);

            return;
        }

        $this->config[self::CONFIG_FILE_ANALYSIS_REQUIRED] = $required;
    }

    public function isAttachTermsToExports(): bool
    {
        return $this->config[self::CONFIG_ATTACH_TERMS_TO_EXPORTS] ?? false;
    }

    public function setAttachTermsToExports(?bool $attach): void
    {
        if (true !== $attach) {
            unset($this->config[self::CONFIG_ATTACH_TERMS_TO_EXPORTS]);

            return;
        }

        $this->config[self::CONFIG_ATTACH_TERMS_TO_EXPORTS] = true;
    }

    /**
     * The path of the rendition files in the export archives (see ExportPathTemplate), null for the default one.
     */
    public function getExportFileNameTemplate(): ?string
    {
        return $this->config[self::CONFIG_EXPORT_FILE_NAME_TEMPLATE] ?? null;
    }

    public function setExportFileNameTemplate(?string $template): void
    {
        if (null === $template || '' === trim($template)) {
            unset($this->config[self::CONFIG_EXPORT_FILE_NAME_TEMPLATE]);

            return;
        }

        $this->config[self::CONFIG_EXPORT_FILE_NAME_TEMPLATE] = trim($template);
    }

    public function getLogo(): ?ImageSet
    {
        return $this->logo;
    }

    public function setLogo(?ImageSet $logo): void
    {
        $this->logo = $logo;
    }

    /**
     * @return list<string>
     */
    public function getEnabledLocales(): array
    {
        return $this->enabledLocales;
    }

    /**
     * @param array<string> $enabledLocales
     */
    public function setEnabledLocales(array $enabledLocales): void
    {
        $this->enabledLocales = array_values($enabledLocales);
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
     * @return list<string>|null
     */
    public function getLocaleFallbacks(): ?array
    {
        return $this->localeFallbacks;
    }

    /**
     * @param array<string>|null $localeFallbacks
     */
    public function setLocaleFallbacks(?array $localeFallbacks): void
    {
        $this->localeFallbacks = null !== $localeFallbacks ? array_values($localeFallbacks) : null;
    }

    public function isPublic(): bool
    {
        return $this->public;
    }

    public function setPublic(bool $public): void
    {
        $this->public = $public;
    }
}
