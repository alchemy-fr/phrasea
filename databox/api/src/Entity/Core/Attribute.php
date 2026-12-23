<?php

declare(strict_types=1);

namespace App\Entity\Core;

use Alchemy\CoreBundle\Util\LocaleUtil;
use Alchemy\ESBundle\Indexer\ESIndexableDeleteDependencyInterface;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Patch;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\Api\Filter\ExactSearchFilter;
use App\Api\Model\Input\Attribute\AttributeBatchReviewInput;
use App\Api\Model\Input\Attribute\AttributeBatchUpdateInput;
use App\Api\Model\Input\Attribute\AttributeInput;
use App\Api\Model\Input\Attribute\AttributeReviewInput;
use App\Api\Model\Output\AttributeOutput;
use App\Api\Processor\AttributeBatchReviewProcessor;
use App\Api\Processor\AttributeReviewProcessor;
use App\Api\Processor\BatchAttributeUpdateProcessor;
use App\Api\Processor\DeleteAttributeProcessor;
use App\Api\Processor\InputMapperProcessor;
use App\Api\Provider\AttributeCollectionProvider;
use App\Attribute\AttributeInterface;
use App\Entity\Traits\AssetAnnotationsTrait;
use App\Repository\Core\AttributeRepository;
use App\Validator\AttributeEntriesConstraint;
use App\Validator\UniqueAttributeConstraint;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\Doctrine\UuidType;
use Symfony\Component\Validator\Constraints as Assert;

#[ApiResource(
    shortName: 'attribute',
    operations: [
        new Get(security: 'is_granted("READ", object)'),
        new Delete(security: 'is_granted("DELETE", object)', processor: DeleteAttributeProcessor::class),
        new Patch(security: 'is_granted("EDIT", object)', processor: InputMapperProcessor::class),
        new GetCollection(
            parameters: [
                'asset' => new QueryParameter(
                    filter: ExactSearchFilter::class,
                    property: 'asset',
                ),
                'asset[]' => new QueryParameter(property: 'asset', openApi: false),
                'assetId' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Asset ID (mandatory without "definition", "asset" is accepted as well)',
                    castToArray: false,
                ),
                'definition' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Attribute definition ID(s) or IRI(s): the values of these definitions across the assets the user can read; "asset" then becomes optional. The pagination applies to the assets (newest first): each page holds every matching value of its assets, and "totalItems" counts the assets',
                ),
                'definition[]' => new QueryParameter(property: 'definition', openApi: false),
                'value' => new QueryParameter(
                    schema: ['type' => 'string'],
                    description: 'Exact value(s), with "definition" only',
                ),
                'value[]' => new QueryParameter(property: 'value', openApi: false),
                'origin' => new QueryParameter(
                    schema: ['type' => 'string', 'enum' => ['machine', 'human', 'fallback', 'initial']],
                    description: 'Origin of the values, with "definition" only',
                    castToArray: false,
                ),
                'status' => new QueryParameter(
                    schema: ['type' => 'string', 'enum' => ['valid', 'review_pending', 'declined']],
                    description: 'Status of the values of the asset, without "definition": "valid" (default) for the values of the asset, "review_pending" for the suggestions waiting for a review, "declined" for the declined ones (these two require the right to edit the attributes of the asset)',
                    castToArray: false,
                ),
                'limit' => new QueryParameter(
                    schema: ['type' => 'integer'],
                    description: 'Number of assets per page (max 100), with "definition" only',
                    castToArray: false,
                ),
                'page' => new QueryParameter(
                    schema: ['type' => 'integer'],
                    castToArray: false,
                ),
            ],
        ),
        new Post(
            extraProperties: [InputMapperProcessor::ENTITY_SECURITY => 'is_granted("CREATE", object)'],
            processor: InputMapperProcessor::class,
        ),
        new Post(
            uriTemplate: '/attributes/batch-update',
            status: 200,
            input: AttributeBatchUpdateInput::class,
            name: 'post_batch',
            processor: BatchAttributeUpdateProcessor::class,
        ),
        new Post(
            uriTemplate: '/attributes/review',
            status: 200,
            description: 'Accept or decline the suggestions of an asset ("assetId"), or the given ones ("ids")',
            input: AttributeBatchReviewInput::class,
            name: 'post_batch_review',
            processor: AttributeBatchReviewProcessor::class,
        ),
        new Post(
            uriTemplate: '/attributes/{id}/review',
            status: 200,
            description: 'Accept or decline a suggestion (a value waiting for a review)',
            input: AttributeReviewInput::class,
            name: 'post_review',
            throwOnNotFound: true,
            processor: AttributeReviewProcessor::class,
        ),
    ],
    normalizationContext: [
        'groups' => [
            Attribute::GROUP_LIST,
        ],
    ],
    input: AttributeInput::class,
    output: AttributeOutput::class,
    provider: AttributeCollectionProvider::class,
)]

#[ORM\Entity(repositoryClass: AttributeRepository::class)]
#[ORM\Index(name: 'attribute_embedding_id_idx', columns: ['id'], options: ['where' => '(embedding IS NOT NULL)'])]
#[UniqueAttributeConstraint]
#[AttributeEntriesConstraint]
class Attribute extends AbstractBaseAttribute implements ESIndexableDeleteDependencyInterface
{
    use AssetAnnotationsTrait;

    final public const string GROUP_READ = 'attr:read';
    final public const string GROUP_LIST = 'attr:index';

    final public const int ORIGIN_MACHINE = 0;
    final public const int ORIGIN_HUMAN = 1;
    final public const int ORIGIN_FALLBACK = 2;
    final public const int ORIGIN_INITIAL = 3;
    final public const int ORIGIN_FALLBACK_PERSISTED = 4;

    final public const array ORIGIN_LABELS = [
        self::ORIGIN_MACHINE => 'machine',
        self::ORIGIN_HUMAN => 'human',
        self::ORIGIN_FALLBACK => 'fallback',
        self::ORIGIN_INITIAL => 'initial',
        self::ORIGIN_FALLBACK_PERSISTED => 'fallback_persisted',
    ];

    final public const int STATUS_VALID = 0;
    final public const int STATUS_REVIEW_PENDING = 1;
    final public const int STATUS_DECLINED = 2;

    final public const array STATUS_LABELS = [
        self::STATUS_VALID => 'valid',
        self::STATUS_REVIEW_PENDING => 'review_pending',
        self::STATUS_DECLINED => 'declined',
    ];

    #[ORM\ManyToOne(targetEntity: Asset::class, inversedBy: 'attributes')]
    #[ORM\JoinColumn(nullable: false)]
    private ?Asset $asset = null;

    #[ORM\Column(type: Types::BOOLEAN, nullable: false)]
    private bool $locked = false;

    #[ORM\ManyToOne(targetEntity: AttributeDefinition::class, inversedBy: 'attributes')]
    #[ORM\JoinColumn(nullable: false)]
    #[Assert\NotNull]
    protected ?AttributeDefinition $definition = null;

    /**
     * Dynamically resolved.
     */
    private ?string $highlight = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: false)]
    #[Assert\NotNull]
    private ?int $origin = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $originVendor = null;

    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    private ?string $originUserId = null;

    /**
     * Could include vendor version, AI parameters, etc.
     */
    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $originVendorContext = null;

    #[ORM\Column(type: Types::SMALLINT, nullable: false)]
    private int $status = self::STATUS_VALID;

    #[ORM\Column(type: Types::FLOAT, nullable: false)]
    private float $confidence = 1.0;

    /**
     * Signature of the annotated region ({m: model, v: float[]}), e.g. the face embedding behind a
     * person value. Never exposed by the API, only indexed in the "face" index (FaceIndex).
     *
     * @var array{m: string, v: float[]}|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $embedding = null;

    public ?AttributeBatchUpdateInput $batchUpdate = null;

    public function getAsset(): ?Asset
    {
        return $this->asset;
    }

    public function setAsset(?Asset $asset): void
    {
        $this->asset = $asset;
    }

    public function getDefinition(): ?AttributeDefinition
    {
        return $this->definition;
    }

    public function setDefinition(?AttributeDefinition $definition): void
    {
        $this->definition = $definition;
    }

    /**
     * Used by ES.
     */
    public function getDefinitionId(): string
    {
        return $this->definition->getId();
    }

    public function hasOrigin(): bool
    {
        return null !== $this->origin;
    }

    public function getOrigin(): int
    {
        return $this->origin;
    }

    public function setOrigin(int $origin): void
    {
        $this->origin = $origin;
    }

    public function getOriginLabel(): string
    {
        return self::ORIGIN_LABELS[$this->origin];
    }

    public function getOriginVendor(): ?string
    {
        return $this->originVendor;
    }

    public function setOriginVendor(?string $originVendor): void
    {
        $this->originVendor = $originVendor;
    }

    public function getOriginUserId(): ?string
    {
        return $this->originUserId;
    }

    public function setOriginUserId(?string $originUserId): void
    {
        $this->originUserId = $originUserId;
    }

    /**
     * Whether a person stands behind the value: written by a user, or written by a machine and
     * accepted by a user (a suggestion keeps its machine origin, the user is its originUserId).
     */
    public function isValidated(): bool
    {
        return self::ORIGIN_HUMAN === $this->origin
            || (self::ORIGIN_MACHINE === $this->origin && null !== $this->originUserId);
    }

    public function getOriginVendorContext(): ?string
    {
        return $this->originVendorContext;
    }

    public function setOriginVendorContext(?string $originVendorContext): void
    {
        $this->originVendorContext = $originVendorContext;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function setStatus(int $status): void
    {
        $this->status = $status;
    }

    public function getStatusLabel(): string
    {
        return self::STATUS_LABELS[$this->status];
    }

    public function getConfidence(): float
    {
        return $this->confidence;
    }

    public function setConfidence(float $confidence): void
    {
        $this->confidence = $confidence;
    }

    /**
     * @return array{m: string, v: float[]}|null
     */
    public function getEmbedding(): ?array
    {
        return $this->embedding;
    }

    /**
     * @param array{m: string, v: float[]}|null $embedding
     */
    public function setEmbedding(?array $embedding): void
    {
        $this->embedding = $embedding;
    }

    public function getIndexableDeleteDependencies(): array
    {
        return [
            $this->getAsset(),
        ];
    }

    public function getHighlight(): ?string
    {
        return $this->highlight;
    }

    public function setHighlight(?string $highlight): void
    {
        $this->highlight = $highlight;
    }

    public function isLocked(): bool
    {
        return $this->locked;
    }

    public function setLocked(bool $locked): void
    {
        $this->locked = $locked;
    }

    public function getNearestWorkspaceLocale(): string
    {
        if (null === $this->locale) {
            return AttributeInterface::NO_LOCALE;
        }

        $enabledLocales = $this->getWorkspace()->getEnabledLocales();

        return LocaleUtil::getBestLocale($enabledLocales, [$this->locale]) ?? $this->locale;
    }

    public function getWorkspace(): Workspace
    {
        return $this->definition->getWorkspace();
    }

    public function getWorkspaceId(): string
    {
        return $this->definition->getWorkspaceId();
    }

    public function getOwnerId(): ?string
    {
        return $this->definition->getOwnerId();
    }
}
