<?php

declare(strict_types=1);

namespace App\Entity\Workflow;

use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\Workflow\State\WorkflowState as ModelWorkflowState;
use Alchemy\WorkflowBundle\Entity\WorkflowState as BaseWorkflowState;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Link;
use ApiPlatform\Metadata\Post;
use ApiPlatform\Metadata\QueryParameter;
use App\Api\Filter\ExactSearchFilter;
use App\Api\Model\Output\WorkflowProgressOutput;
use App\Api\Model\Output\WorkflowStateOutput;
use App\Api\Processor\CancelWorkflowProcessor;
use App\Api\Processor\RerunWorkflowJobProcessor;
use App\Api\Provider\WorkflowStateCollectionProvider;
use App\Api\Serializer\Normalizer\WorkflowStateDumpNormalizer;
use App\Entity\Core\Asset;
use App\Service\Asset\WorkspaceAssetIngester;
use App\Service\Workflow\Event\IncomingUploaderFileWorkflowEvent;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

#[ApiResource(
    shortName: 'workflows',
    operations: [
        new Get(
            normalizationContext: [WorkflowStateDumpNormalizer::CONTEXT_KEY => true],
            security: 'is_granted("READ", object)',
        ),
        new Post(
            uriTemplate: '/workflows/{id}/jobs/{jobId}/rerun',
            throwOnNotFound: true,
            uriVariables: [
                'id' => new Link(fromClass: self::class, identifiers: ['id']),
            ],
            status: 200,
            normalizationContext: [WorkflowStateDumpNormalizer::CONTEXT_KEY => true],
            security: 'is_granted("EDIT", object)',
            input: false,
            processor: RerunWorkflowJobProcessor::class,
        ),
        new Post(
            uriTemplate: '/workflows/{id}/cancel',
            throwOnNotFound: true,
            uriVariables: [
                'id' => new Link(fromClass: self::class, identifiers: ['id']),
            ],
            status: 200,
            normalizationContext: [WorkflowStateDumpNormalizer::CONTEXT_KEY => true],
            security: 'is_granted("EDIT", object)',
            input: false,
            processor: CancelWorkflowProcessor::class,
        ),
        new GetCollection(
            normalizationContext: [
                'groups' => [self::GROUP_LIST],
            ],
            security: 'is_granted("'.JwtUser::IS_AUTHENTICATED_FULLY.'")',
            output: WorkflowStateOutput::class,
            parameters: [
                'asset' => new QueryParameter(
                    filter: ExactSearchFilter::class,
                    property: 'asset',
                ),
                'asset[]' => new QueryParameter(property: 'asset', openApi: false),
                'status' => new QueryParameter(
                    filter: ExactSearchFilter::class,
                    property: 'status',
                    schema: ['type' => 'integer'],
                ),
                'status[]' => new QueryParameter(property: 'status', openApi: false),
                'type' => new QueryParameter(
                    filter: ExactSearchFilter::class,
                    property: 'type',
                    description: 'Workflow name before its first ":", e.g. "asset-ingest"',
                ),
                'type[]' => new QueryParameter(property: 'type', openApi: false),
                'workspace' => new QueryParameter(
                    filter: ExactSearchFilter::class,
                    property: 'workspaceId',
                    schema: ['type' => 'string', 'format' => 'uuid'],
                ),
                'workspace[]' => new QueryParameter(property: 'workspaceId', openApi: false),
                'operationTask' => new QueryParameter(
                    filter: ExactSearchFilter::class,
                    property: 'operationTaskId',
                    schema: ['type' => 'string', 'format' => 'uuid'],
                    description: 'The operation task that started the workflows',
                ),
                'operationTask[]' => new QueryParameter(property: 'operationTaskId', openApi: false),
                // Applied by WorkflowStateExtension
                'startedAt[after]' => new QueryParameter(
                    schema: ['type' => 'string', 'format' => 'date-time'],
                    castToArray: false,
                ),
                'startedAt[before]' => new QueryParameter(
                    schema: ['type' => 'string', 'format' => 'date-time'],
                    castToArray: false,
                ),
                'order[startedAt]' => new QueryParameter(
                    schema: ['type' => 'string', 'enum' => ['asc', 'desc']],
                    castToArray: false,
                ),
                'order[endedAt]' => new QueryParameter(
                    schema: ['type' => 'string', 'enum' => ['asc', 'desc']],
                    description: 'The workflows without end date (running or cancelled) come first in "desc", last in "asc"',
                    castToArray: false,
                ),
            ],
            provider: WorkflowStateCollectionProvider::class,
        )],
)]
#[ORM\Entity]
#[ORM\Index(name: 'workflow_state_type_started_at', columns: ['type', 'started_at'])]
#[ORM\Index(name: 'workflow_state_workspace_started_at', columns: ['workspace_id', 'started_at'])]
// With the id: the runs without end date tie on NULL, by thousands
#[ORM\Index(name: 'workflow_state_ended_at_id', columns: ['ended_at', 'id'])]
#[ORM\Index(name: 'workflow_state_task_started_at', columns: ['operation_task_id', 'started_at'], options: ['where' => '(operation_task_id IS NOT NULL)'])]
#[ORM\Index(name: 'workflow_state_task_status_started_at', columns: ['operation_task_id', 'status', 'started_at'], options: ['where' => '(operation_task_id IS NOT NULL)'])]
class WorkflowState extends BaseWorkflowState
{
    final public const string INITIATOR_ID = 'initiatorId';
    final public const string GROUP_LIST = 'workflow:index';
    private const int TYPE_LENGTH = 100;

    #[ORM\Column(type: Types::STRING, length: 36, nullable: true)]
    private ?string $initiatorId = null;

    #[ORM\ManyToOne(targetEntity: Asset::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'CASCADE')]
    private ?Asset $asset = null;

    /**
     * Rank of this run among the runs of the same workflow on the same asset
     * (1 for the first ingest of an asset), set when it is created.
     */
    #[ORM\Column(type: Types::INTEGER, nullable: true)]
    private ?int $number = null;

    /**
     * The workflow name before its first ":" (e.g. "asset-ingest" for "asset-ingest:<workspace id>").
     */
    #[ORM\Column(type: Types::STRING, length: self::TYPE_LENGTH, nullable: true)]
    private ?string $type = null;

    /**
     * No foreign key: the workflows outlive their workspace.
     */
    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    private ?UuidInterface $workspaceId = null;

    /**
     * The operation task that started the workflow (WorkspaceAssetIngester::CONTEXT_OPERATION_TASK_ID).
     * No foreign key: the workflows outlive their task.
     */
    #[ORM\Column(type: UuidType::NAME, nullable: true)]
    private ?UuidInterface $operationTaskId = null;

    /**
     * Set by WorkflowStateCollectionProvider, for a running workflow.
     */
    private ?WorkflowProgressOutput $progress = null;

    #[\Override]
    public function setState(ModelWorkflowState $state, EntityManagerInterface $em): void
    {
        parent::setState($state, $em);

        $event = $state->getEvent();
        if (null !== $event) {
            $inputs = $event->getInputs();

            if (IncomingUploaderFileWorkflowEvent::EVENT !== $event->getName() && isset($inputs['assetId'])) {
                $this->asset = $em->getReference(Asset::class, $inputs['assetId']);
            }
        }

        $context = $state->getContext();
        if (isset($context[self::INITIATOR_ID])) {
            $this->initiatorId = $context[self::INITIATOR_ID];
        }

        // Same rules as the backfill of the existing rows (Version20261221100000)
        $name = $state->getWorkflowName();
        $parts = explode(':', $name);
        $this->type = substr($parts[0], 0, self::TYPE_LENGTH);
        $this->workspaceId = self::toUuid($parts[1] ?? null) ?? self::toUuid($event?->getInputs()['workspaceId'] ?? null);
        $this->operationTaskId = self::toUuid($context[WorkspaceAssetIngester::CONTEXT_OPERATION_TASK_ID] ?? null);
    }

    private static function toUuid(mixed $value): ?UuidInterface
    {
        return \is_string($value) && Uuid::isValid($value) ? Uuid::fromString($value) : null;
    }

    public function getInitiatorId(): ?string
    {
        return $this->initiatorId;
    }

    public function getAsset(): ?Asset
    {
        return $this->asset;
    }

    public function getNumber(): ?int
    {
        return $this->number;
    }

    public function setNumber(?int $number): void
    {
        $this->number = $number;
    }

    public function getType(): ?string
    {
        return $this->type;
    }

    public function getWorkspaceId(): ?string
    {
        return null !== $this->workspaceId ? (string) $this->workspaceId : null;
    }

    public function getOperationTaskId(): ?string
    {
        return null !== $this->operationTaskId ? (string) $this->operationTaskId : null;
    }

    public function getProgress(): ?WorkflowProgressOutput
    {
        return $this->progress;
    }

    public function setProgress(?WorkflowProgressOutput $progress): void
    {
        $this->progress = $progress;
    }
}
