<?php

declare(strict_types=1);

namespace App\Service\Asset;

use Alchemy\Workflow\WorkflowOrchestrator;
use App\Consumer\Handler\IngestNextWorkspaceAsset;
use App\Entity\Core\Asset;
use App\Entity\Workflow\WorkflowState;
use App\OperationTask\OperationTaskProgress;
use App\OperationTask\RunContext;
use App\Repository\Core\AssetRepository;
use App\Service\Workflow\Event\AssetIngestWorkflowEvent;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class WorkspaceAssetIngester
{
    /**
     * Key of the workflow context holding the operation task that started the workflow.
     */
    final public const string CONTEXT_OPERATION_TASK_ID = 'operationTaskId';

    public function __construct(
        private AssetRepository $assetRepository,
        private WorkflowOrchestrator $workflowOrchestrator,
        private MessageBusInterface $bus,
        private OperationTaskProgress $taskProgress,
    ) {
    }

    /**
     * Throttled ingest: at most $concurrency assets of the workspace have ingest workflows
     * running at a time. Each IngestNextWorkspaceAsset message starts the workflows of the
     * next asset (WorkspaceIngestDriver); the end of the last workflow of an asset counts it
     * and dispatches the next message (WorkspaceIngestWorkflowListener). The task completes
     * when the workflows of its last asset end.
     *
     * Only the assets created before the task started are ingested: the others are
     * ingested by their own upload.
     */
    public function ingestWorkspaceAssets(string $workspaceId, RunContext $context, int $concurrency): void
    {
        $taskId = $context->getTaskId();
        $this->taskProgress->init($taskId);

        $total = $this->assetRepository->countByWorkspace($workspaceId, $context->getStartedAt());
        if (0 === $total) {
            return;
        }

        $this->taskProgress->setItemTotal($taskId, $total);

        $concurrency = min($concurrency, $total);
        $context->getOutput()->writeln(sprintf('<info>Ingesting %d asset(s), %d at a time.</info>', $total, $concurrency));
        $context->deferCompletion();

        for ($i = 0; $i < $concurrency; ++$i) {
            $this->bus->dispatch(new IngestNextWorkspaceAsset($taskId));
        }
    }

    /**
     * Trigger the ingest workflows of a single asset.
     *
     * @return int The number of started workflows
     */
    public function ingestAsset(Asset $asset, ?string $ownerId, ?string $operationTaskId = null): int
    {
        $context = [
            WorkflowState::INITIATOR_ID => $ownerId ?? $asset->getOwnerId(),
        ];
        if (null !== $operationTaskId) {
            $context[self::CONTEXT_OPERATION_TASK_ID] = $operationTaskId;
        }

        return $this->workflowOrchestrator->dispatchEvent(
            AssetIngestWorkflowEvent::createEvent($asset->getId(), $asset->getWorkspaceId()),
            $context,
        );
    }
}
