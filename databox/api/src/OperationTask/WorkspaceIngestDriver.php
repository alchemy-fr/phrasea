<?php

declare(strict_types=1);

namespace App\OperationTask;

use Alchemy\Workflow\State\WorkflowState as ModelWorkflowState;
use Alchemy\Workflow\WorkflowOrchestrator;
use App\Entity\Admin\OperationTask;
use App\Entity\Admin\OperationTaskItem;
use App\Entity\Core\Asset;
use App\Entity\Workflow\WorkflowState;
use App\Repository\Core\AssetRepository;
use App\Service\Asset\WorkspaceAssetIngester;
use Doctrine\DBAL\LockMode;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Query;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Doctrine\UuidType;

/**
 * Drives a workspace ingestion task (ingest_workspace_assets): its assets are claimed one
 * at a time in id order (OperationTaskItem), and an asset holds its place among the
 * assets in progress until its last ingest workflow ends.
 *
 * Whoever marks an asset done (completeItem) hands its place over to the next asset:
 * the starter when the asset has no running workflow, WorkspaceIngestWorkflowListener
 * otherwise. A workflow stuck forever keeps its place: cancelling it releases the place.
 */
final class WorkspaceIngestDriver
{
    /**
     * Items whose workflows this process is starting: a workflow ending meanwhile
     * (synchronous transports) is checked by the starter once every workflow is started.
     *
     * @var array<string, true>
     */
    private array $starting = [];

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly AssetRepository $assetRepository,
        private readonly WorkspaceAssetIngester $ingester,
        private readonly OperationTaskProgress $taskProgress,
        private readonly OperationTaskPusher $taskPusher,
        private readonly WorkflowOrchestrator $workflowOrchestrator,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Starts the workflows of the next assets of the task, until one of them keeps running.
     */
    public function startNext(string $taskId): void
    {
        while (null !== $item = $this->claimNextAsset($taskId)) {
            $running = $this->start($item);
            // The workflows started change the summary of the task's workflows
            $this->taskPusher->progress($taskId);
            if ($running) {
                return;
            }

            if (!$this->completeItem($item)) {
                // Counted meanwhile by the end of its workflows, which handed its place over
                return;
            }
        }

        $this->taskProgress->finalizeIfComplete($taskId);
    }

    /**
     * Claims the asset following the last claimed one, under a lock of the task so that
     * concurrent claims neither take the same asset nor skip one.
     */
    public function claimNextAsset(string $taskId): ?OperationTaskItem
    {
        return $this->em->wrapInTransaction(function () use ($taskId): ?OperationTaskItem {
            $task = $this->em->createQueryBuilder()
                ->select('t')
                ->from(OperationTask::class, 't')
                ->andWhere('t.id = :id')
                ->setParameter('id', $taskId)
                ->getQuery()
                ->setLockMode(LockMode::PESSIMISTIC_WRITE)
                ->setHint(Query::HINT_REFRESH, true)
                ->getOneOrNullResult();
            if (!$task instanceof OperationTask || OperationTask::STATUS_IN_PROGRESS !== $task->getStatus()) {
                return null;
            }

            $assetId = $this->assetRepository->findNextIdByWorkspace(
                $task->getPayload()['workspaceId'] ?? '',
                $task->getItemCursor(),
                $task->getStartedAt() ?? new \DateTimeImmutable(),
            );

            if (null === $assetId) {
                $this->adjustItemTotal($task);

                return null;
            }

            // Not a flush of the task: it would overwrite the progress counted concurrently
            $this->em->createQuery(sprintf('UPDATE %s t SET t.itemCursor = :cursor WHERE t.id = :id', OperationTask::class))
                ->setParameter('cursor', $assetId, UuidType::NAME)
                ->setParameter('id', $taskId)
                ->execute();

            $item = new OperationTaskItem($task, $assetId, new \DateTimeImmutable());
            $this->em->persist($item);
            $this->em->flush();

            return $item;
        });
    }

    /**
     * Every asset is claimed: an asset deleted before its claim is not part of the task.
     */
    private function adjustItemTotal(OperationTask $task): void
    {
        $claimed = (int) $this->em->createQueryBuilder()
            ->select('COUNT(i.id)')
            ->from(OperationTaskItem::class, 'i')
            ->andWhere('i.task = :task')
            ->setParameter('task', $task->getId())
            ->getQuery()
            ->getSingleScalarResult();

        if ($claimed !== $task->getItemTotal()) {
            $this->taskProgress->setItemTotal($task->getId(), $claimed);
        }
    }

    /**
     * @return bool Whether workflows of the asset are running
     */
    private function start(OperationTaskItem $item): bool
    {
        $asset = $this->em->find(Asset::class, $item->getAssetId());
        if (null === $asset) {
            // Deleted since its claim
            return false;
        }

        $this->starting[$item->getId()] = true;
        try {
            $this->ingester->ingestAsset($asset, $item->getTask()->getOwnerId(), $item->getTaskId());
        } catch (\Throwable $e) {
            // A single failing asset must not stall the whole task.
            $this->logger->error(sprintf('Failed to trigger ingest for asset "%s": %s', $item->getAssetId(), $e->getMessage()), [
                'exception' => $e,
            ]);
        } finally {
            unset($this->starting[$item->getId()]);
        }

        return $this->hasRunningWorkflows($item);
    }

    /**
     * Marks the asset done and counts it, exactly once.
     *
     * @return bool Whether this call marked it done
     */
    public function completeItem(OperationTaskItem $item): bool
    {
        $updated = $this->em->createQuery(sprintf('UPDATE %s i SET i.doneAt = :now WHERE i.id = :id AND i.doneAt IS NULL', OperationTaskItem::class))
            ->setParameter('now', new \DateTimeImmutable(), Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $item->getId())
            ->execute();

        if (0 === $updated) {
            return false;
        }

        $this->taskProgress->increment($item->getTaskId());
        $this->taskProgress->finalizeIfComplete($item->getTaskId());

        return true;
    }

    /**
     * Called when a workflow started by the task for this asset ends.
     *
     * @return bool Whether the asset has been counted, its place to be handed over
     */
    public function onWorkflowEnded(string $taskId, string $assetId): bool
    {
        $item = $this->em->createQueryBuilder()
            ->select('i')
            ->from(OperationTaskItem::class, 'i')
            ->andWhere('i.task = :task')
            ->andWhere('i.assetId = :asset')
            ->andWhere('i.doneAt IS NULL')
            ->setParameter('task', $taskId)
            ->setParameter('asset', $assetId, UuidType::NAME)
            ->getQuery()
            ->getOneOrNullResult();

        if (!$item instanceof OperationTaskItem
            || isset($this->starting[$item->getId()])
            || $this->hasRunningWorkflows($item)) {
            return false;
        }

        return $this->completeItem($item);
    }

    public function isInProgress(string $taskId): bool
    {
        $status = $this->em->createQueryBuilder()
            ->select('t.status')
            ->from(OperationTask::class, 't')
            ->andWhere('t.id = :id')
            ->setParameter('id', $taskId)
            ->getQuery()
            ->getOneOrNullResult(Query::HYDRATE_SINGLE_SCALAR);

        return null !== $status && OperationTask::STATUS_IN_PROGRESS === (int) $status;
    }

    public function hasRunningWorkflows(OperationTaskItem $item): bool
    {
        return [] !== $this->findRunningWorkflowIds($item);
    }

    /**
     * The workflows started by the task for the asset that have not ended yet. A cancelled
     * workflow has no end date: its status tells it is over.
     *
     * @return string[]
     */
    public function findRunningWorkflowIds(OperationTaskItem $item): array
    {
        /** @var WorkflowState[] $states */
        $states = $this->em->createQueryBuilder()
            ->select('w')
            ->from(WorkflowState::class, 'w')
            ->andWhere('w.asset = :asset')
            ->andWhere('w.status = :started')
            ->andWhere('w.startedAt >= :claimedAt')
            ->setParameter('asset', $item->getAssetId())
            ->setParameter('started', ModelWorkflowState::STATUS_STARTED)
            ->setParameter('claimedAt', $item->getClaimedAt(), Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->getResult();

        $ids = [];
        foreach ($states as $state) {
            if (($state->getContext()[WorkspaceAssetIngester::CONTEXT_OPERATION_TASK_ID] ?? null) === $item->getTaskId()) {
                $ids[] = $state->getId();
            }
        }

        return $ids;
    }

    /**
     * Cancels the workflows still running of a cancelled task. Their end counts their asset
     * but hands nothing over: the task is no longer in progress.
     */
    public function cancelRunningWorkflows(string $taskId): void
    {
        /** @var OperationTaskItem[] $items */
        $items = $this->em->createQueryBuilder()
            ->select('i')
            ->from(OperationTaskItem::class, 'i')
            ->andWhere('i.task = :task')
            ->andWhere('i.doneAt IS NULL')
            ->setParameter('task', $taskId)
            ->getQuery()
            ->getResult();

        foreach ($items as $item) {
            foreach ($this->findRunningWorkflowIds($item) as $workflowId) {
                try {
                    $this->workflowOrchestrator->cancelWorkflow($workflowId);
                } catch (\Throwable $e) {
                    $this->logger->error(sprintf('Failed to cancel workflow "%s" of task "%s": %s', $workflowId, $taskId, $e->getMessage()), [
                        'exception' => $e,
                    ]);
                }
            }
        }
    }
}
