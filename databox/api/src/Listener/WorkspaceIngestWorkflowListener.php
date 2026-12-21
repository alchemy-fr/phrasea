<?php

declare(strict_types=1);

namespace App\Listener;

use Alchemy\Workflow\Listener\WorkflowUpdateEvent;
use Alchemy\Workflow\State\WorkflowState;
use App\Consumer\Handler\IngestNextWorkspaceAsset;
use App\OperationTask\OperationTaskPusher;
use App\OperationTask\WorkspaceIngestDriver;
use App\Service\Asset\WorkspaceAssetIngester;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The end of the last workflow of an asset of a workspace ingestion task counts the asset
 * and hands its place over to the next asset of the task.
 *
 * The next asset is started by a message rather than here: this listener runs in the
 * worker of the job that ended the workflow, sometimes in an HTTP request.
 */
#[AsEventListener(event: WorkflowUpdateEvent::class, method: 'onWorkflowUpdate')]
final readonly class WorkspaceIngestWorkflowListener
{
    public function __construct(
        private WorkspaceIngestDriver $driver,
        private OperationTaskPusher $taskPusher,
        private MessageBusInterface $bus,
    ) {
    }

    public function onWorkflowUpdate(WorkflowUpdateEvent $event): void
    {
        $state = $event->getState();
        if (!in_array($state->getStatus(), [
            WorkflowState::STATUS_SUCCESS,
            WorkflowState::STATUS_FAILURE,
            WorkflowState::STATUS_CANCELLED,
        ], true)) {
            return;
        }

        $taskId = $state->getContext()[WorkspaceAssetIngester::CONTEXT_OPERATION_TASK_ID] ?? null;
        $assetId = $state->getEvent()?->getInputs()['assetId'] ?? null;
        if (!is_string($taskId) || !is_string($assetId)) {
            return;
        }

        $handOver = $this->driver->onWorkflowEnded($taskId, $assetId) && $this->driver->isInProgress($taskId);
        // Every workflow end changes the summary of the task's workflows
        $this->taskPusher->progress($taskId);

        if ($handOver) {
            $this->bus->dispatch(new IngestNextWorkspaceAsset($taskId));
        }
    }
}
