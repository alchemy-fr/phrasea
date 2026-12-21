<?php

declare(strict_types=1);

namespace App\Tests\Functional\OperationTask;

use Alchemy\Workflow\Date\MicroDateTime;
use Alchemy\Workflow\Listener\WorkflowUpdateEvent;
use Alchemy\Workflow\State\Repository\StateRepositoryInterface;
use Alchemy\Workflow\State\WorkflowState as ModelWorkflowState;
use Alchemy\Workflow\WorkflowOrchestrator;
use App\Consumer\Handler\IngestNextWorkspaceAsset;
use App\Consumer\Handler\IngestNextWorkspaceAssetHandler;
use App\Consumer\WorkerQueue;
use App\Entity\Admin\OperationTask;
use App\Entity\Admin\OperationTaskItem;
use App\Entity\Core\Workspace;
use App\Entity\Workflow\WorkflowState;
use App\OperationTask\OperationTaskManager;
use App\OperationTask\OperationTaskRegistry;
use App\OperationTask\Task\IngestWorkspaceAssetsTask;
use App\Service\Asset\WorkspaceAssetIngester;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\InterceptedTransports;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Workspace ingestion (ingest_workspace_assets): at most "concurrency" assets have ingest
 * workflows running, the end of the workflows of an asset counts it and starts the next one.
 *
 * Every queue is intercepted: no workflow job runs, a workflow stays started until the test ends it.
 */
final class IngestWorkspaceAssetsTaskTest extends AbstractDataboxTestCase
{
    private const array QUEUES = [
        WorkerQueue::P1,
        WorkerQueue::P2,
        WorkerQueue::HEAVY,
        WorkerQueue::HEAVY_LOW,
        WorkerQueue::BULK,
        WorkerQueue::BULK_HEAVY,
        WorkerQueue::BULK_HEAVY_LOW,
    ];

    private ?InterceptedTransports $queues = null;
    private ?Workspace $workspace = null;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $this->queues = InterceptedTransports::intercept(self::getContainer(), ...self::QUEUES);
    }

    /**
     * @return iterable<string, array{0: array<string, mixed>}>
     */
    public static function getValidPayloads(): iterable
    {
        yield 'no concurrency' => [[]];
        yield 'empty concurrency' => [['concurrency' => '']];
        yield 'concurrency as a string' => [['concurrency' => '3']];
        yield 'concurrency as an integer' => [['concurrency' => 3]];
        yield 'maximum concurrency' => [['concurrency' => IngestWorkspaceAssetsTask::MAX_CONCURRENCY]];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('getValidPayloads')]
    public function testAValidConcurrencyIsAccepted(array $payload): void
    {
        $this->getTaskHandler()->validate(['workspaceId' => 'ws', ...$payload]);

        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{0: int|string}>
     */
    public static function getInvalidConcurrencies(): iterable
    {
        yield 'zero' => [0];
        yield 'negative' => ['-1'];
        yield 'above the maximum' => [101];
        yield 'not a number' => ['abc'];
        yield 'decimal' => ['1.5'];
    }

    #[DataProvider('getInvalidConcurrencies')]
    public function testAnInvalidConcurrencyIsRejected(int|string $concurrency): void
    {
        $this->expectException(BadRequestHttpException::class);

        $this->getTaskHandler()->validate(['workspaceId' => 'ws', 'concurrency' => $concurrency]);
    }

    public function testTheTaskStartsAtMostConcurrencyAssets(): void
    {
        $this->createAssets(5);

        $taskId = $this->runTask('2');

        $task = $this->findTask($taskId);
        $this->assertSame(OperationTask::STATUS_IN_PROGRESS, $task->getStatus());
        $this->assertSame(5, $task->getItemTotal());
        $this->assertSame(0, $task->getProgress());
        $this->assertStringContainsString('Ingesting 5 asset(s), 2 at a time.', $task->getOutput());
        $this->assertSame(2, $this->countNextMessages($taskId));
        $this->assertSame([], $this->getClaimedAssetIds($taskId));
    }

    public function testTheConcurrencyDefaultsToTen(): void
    {
        $this->createAssets(12);

        $taskId = $this->runTask();

        $this->assertSame(IngestWorkspaceAssetsTask::DEFAULT_CONCURRENCY, $this->countNextMessages($taskId));
    }

    public function testAWorkspaceWithoutAssetIsCompletedAtOnce(): void
    {
        $this->workspace = $this->createWorkspace();

        $taskId = $this->runTask();

        $this->assertSame(OperationTask::STATUS_COMPLETED, $this->findTask($taskId)->getStatus());
        $this->assertSame(0, $this->countNextMessages($taskId));
    }

    public function testEachMessageStartsTheNextAssetInIdOrder(): void
    {
        $assetIds = $this->createAssets(3);
        $taskId = $this->runTask('3');

        foreach ($assetIds as $i => $assetId) {
            $this->handleNext($taskId);

            $this->assertSame(array_slice($assetIds, 0, $i + 1), $this->getClaimedAssetIds($taskId));
            $workflows = $this->findWorkflows($assetId);
            $this->assertNotEmpty($workflows);
            foreach ($workflows as $workflow) {
                $this->assertSame(ModelWorkflowState::STATUS_STARTED, $workflow->getStatus());
                $this->assertSame($taskId, $workflow->getContext()[WorkspaceAssetIngester::CONTEXT_OPERATION_TASK_ID]);
                $this->assertSame($taskId, $workflow->getOperationTaskId());
                $this->assertSame($this->workspace->getId(), $workflow->getWorkspaceId());
                $this->assertSame('asset-ingest', $workflow->getType());
                $this->assertSame('custom_owner', $workflow->getInitiatorId());
            }
        }

        // Every asset is claimed
        $this->handleNext($taskId);

        $this->assertSame($assetIds, $this->getClaimedAssetIds($taskId));
        $task = $this->findTask($taskId);
        $this->assertSame(OperationTask::STATUS_IN_PROGRESS, $task->getStatus());
        $this->assertSame(0, $task->getProgress());
    }

    public function testACancelledTaskStartsNothing(): void
    {
        $this->createAssets(1);
        $taskId = $this->runTask();
        $this->setTaskStatus($taskId, OperationTask::STATUS_CANCELLED);

        $this->handleNext($taskId);

        $this->assertSame([], $this->getClaimedAssetIds($taskId));
    }

    public function testAnAssetDeletedBeforeItsTurnIsLeftOutOfTheTotal(): void
    {
        $assetIds = $this->createAssets(3);
        $taskId = $this->runTask('1');
        self::getEntityManager()->getConnection()->delete('asset', ['id' => $assetIds[1]]);

        $this->handleNext($taskId);
        $this->endWorkflows($assetIds[0]);
        $this->handleNext($taskId);
        $this->endWorkflows($assetIds[2]);
        // Sent by the end of the workflows of the last asset: no asset left
        $this->handleNext($taskId);

        $this->assertSame([$assetIds[0], $assetIds[2]], $this->getClaimedAssetIds($taskId));
        $task = $this->findTask($taskId);
        $this->assertSame(2, $task->getItemTotal());
        $this->assertSame(2, $task->getProgress());
        $this->assertSame(OperationTask::STATUS_COMPLETED, $task->getStatus());
    }

    public function testTheEndOfTheWorkflowsOfAnAssetCountsItAndStartsTheNext(): void
    {
        $assetIds = $this->createAssets(2);
        $taskId = $this->runTask('1');
        $this->handleNext($taskId);
        $this->queues->reset();

        $states = $this->endWorkflows($assetIds[0]);

        $task = $this->findTask($taskId);
        $this->assertSame(1, $task->getProgress());
        $this->assertSame(OperationTask::STATUS_IN_PROGRESS, $task->getStatus());
        $this->assertSame(1, $this->countNextMessages($taskId));

        // The same event replayed
        foreach ($states as $state) {
            $this->dispatchUpdate($state);
        }
        // A job of the workflow re-run, then the workflow ended again
        foreach ($states as $state) {
            $state->setStatus(ModelWorkflowState::STATUS_STARTED);
            $this->dispatchUpdate($state);
            $this->endWorkflow($state->getId(), ModelWorkflowState::STATUS_FAILURE);
        }

        $this->assertSame(1, $this->findTask($taskId)->getProgress());
        $this->assertSame(1, $this->countNextMessages($taskId));

        $this->handleNext($taskId);
        $this->endWorkflows($assetIds[1], ModelWorkflowState::STATUS_FAILURE);

        $task = $this->findTask($taskId);
        $this->assertSame(2, $task->getProgress());
        $this->assertSame(OperationTask::STATUS_COMPLETED, $task->getStatus());
        $this->assertSame(1, $this->countNextMessages($taskId));
    }

    public function testACancelledWorkflowReleasesItsAsset(): void
    {
        $assetIds = $this->createAssets(1);
        $taskId = $this->runTask();
        $this->handleNext($taskId);

        foreach ($this->findWorkflows($assetIds[0]) as $workflow) {
            self::getService(WorkflowOrchestrator::class)->cancelWorkflow($workflow->getId());
        }

        $task = $this->findTask($taskId);
        $this->assertSame(1, $task->getProgress());
        $this->assertSame(OperationTask::STATUS_COMPLETED, $task->getStatus());
    }

    public function testUnrelatedWorkflowUpdatesAreIgnored(): void
    {
        $assetIds = $this->createAssets(1);
        $taskId = $this->runTask();
        $this->handleNext($taskId);
        $this->queues->reset();
        $ingester = self::getService(WorkspaceAssetIngester::class);

        // Not ended
        foreach ($this->findWorkflows($assetIds[0]) as $workflow) {
            $this->dispatchUpdate($this->getStateRepository()->getWorkflowState($workflow->getId()));
        }

        // Started by someone else on the same asset
        $asset = $this->findAsset($assetIds[0]);
        $before = $this->getWorkflowIds($assetIds[0]);
        $ingester->ingestAsset($asset, null);
        foreach (array_diff($this->getWorkflowIds($assetIds[0]), $before) as $workflowId) {
            $this->endWorkflow($workflowId);
        }

        // Started for the task on an asset it has not claimed
        $other = $this->createAsset(['workspace' => $this->createWorkspace(['name' => 'Other', 'slug' => 'other'])]);
        $ingester->ingestAsset($other, null, $taskId);
        $this->endWorkflows($other->getId());

        $task = $this->findTask($taskId);
        $this->assertSame(0, $task->getProgress());
        $this->assertSame(OperationTask::STATUS_IN_PROGRESS, $task->getStatus());
        $this->assertSame(0, $this->countNextMessages($taskId));
    }

    public function testAnAssetIsCountedWhenItsLastWorkflowEnds(): void
    {
        $assetIds = $this->createAssets(1);
        $taskId = $this->runTask();
        $this->handleNext($taskId);
        $first = $this->getWorkflowIds($assetIds[0]);
        self::getService(WorkspaceAssetIngester::class)->ingestAsset($this->findAsset($assetIds[0]), null, $taskId);
        $second = array_values(array_diff($this->getWorkflowIds($assetIds[0]), $first));
        $this->assertNotEmpty($second);

        foreach ($first as $workflowId) {
            $this->endWorkflow($workflowId);
        }

        $this->assertSame(0, $this->findTask($taskId)->getProgress());

        foreach ($second as $workflowId) {
            $this->endWorkflow($workflowId);
        }

        $task = $this->findTask($taskId);
        $this->assertSame(1, $task->getProgress());
        $this->assertSame(OperationTask::STATUS_COMPLETED, $task->getStatus());
    }

    public function testWorkflowsEndingWhileStartedCountTheirAssetAtOnce(): void
    {
        $this->createAssets(2);
        $taskId = $this->runTask('1');
        // The jobs run synchronously: the workflows end while they are started
        InterceptedTransports::stop(self::getContainer(), WorkerQueue::P2, WorkerQueue::HEAVY, WorkerQueue::HEAVY_LOW);
        $this->queues->reset();

        $this->handleNext($taskId);

        $task = $this->findTask($taskId);
        $this->assertSame(2, $task->getProgress());
        $this->assertSame(OperationTask::STATUS_COMPLETED, $task->getStatus());
        $this->assertSame(0, $this->countNextMessages($taskId));
    }

    private function getTaskHandler(): IngestWorkspaceAssetsTask
    {
        $handler = self::getService(OperationTaskRegistry::class)->getTask(IngestWorkspaceAssetsTask::NAME);
        $this->assertInstanceOf(IngestWorkspaceAssetsTask::class, $handler);

        return $handler;
    }

    /**
     * @return string[] the ids of the assets, in id order
     */
    private function createAssets(int $count): array
    {
        $this->workspace = $this->createWorkspace();
        $ids = [];
        for ($i = 0; $i < $count; ++$i) {
            $ids[] = $this->createAsset(['workspace' => $this->workspace])->getId();
        }
        sort($ids);

        return $ids;
    }

    private function runTask(?string $concurrency = null): string
    {
        $em = self::getEntityManager();
        $task = new OperationTask();
        $task->setOwnerId('custom_owner');
        $task->setTask(IngestWorkspaceAssetsTask::NAME);
        $task->setPayload(array_filter([
            'workspaceId' => $this->workspace->getId(),
            'concurrency' => $concurrency,
        ]));
        $em->persist($task);
        $em->flush();

        self::getService(OperationTaskManager::class)->handleTask($task);

        return $task->getId();
    }

    private function handleNext(string $taskId): void
    {
        self::getService(IngestNextWorkspaceAssetHandler::class)(new IngestNextWorkspaceAsset($taskId));
    }

    private function setTaskStatus(string $taskId, int $status): void
    {
        self::getEntityManager()->getConnection()->update('operation_task', ['status' => $status], ['id' => $taskId]);
    }

    private function findTask(string $id): OperationTask
    {
        $em = self::getEntityManager();
        $em->clear();

        return $em->find(OperationTask::class, $id);
    }

    private function countNextMessages(string $taskId): int
    {
        return count(array_filter(
            $this->queues->getSent(),
            static fn ($envelope): bool => $envelope->getMessage() instanceof IngestNextWorkspaceAsset
                && $envelope->getMessage()->taskId === $taskId,
        ));
    }

    /**
     * @return string[] in id order
     */
    private function getClaimedAssetIds(string $taskId): array
    {
        $em = self::getEntityManager();
        $em->clear();
        $ids = array_map(
            static fn (OperationTaskItem $item): string => $item->getAssetId(),
            $em->getRepository(OperationTaskItem::class)->findBy(['task' => $taskId]),
        );
        sort($ids);

        return $ids;
    }

    /**
     * Without clearing the entity manager: the state repository keeps the job states it loaded.
     *
     * @return WorkflowState[]
     */
    private function findWorkflows(string $assetId): array
    {
        return self::getEntityManager()->getRepository(WorkflowState::class)->findBy(['asset' => $assetId]);
    }

    /**
     * @return string[]
     */
    private function getWorkflowIds(string $assetId): array
    {
        return array_map(static fn (WorkflowState $workflow): string => $workflow->getId(), $this->findWorkflows($assetId));
    }

    private function getStateRepository(): StateRepositoryInterface
    {
        return self::getService(StateRepositoryInterface::class);
    }

    /**
     * Ends every workflow of the asset, as its last job would.
     *
     * @return ModelWorkflowState[]
     */
    private function endWorkflows(string $assetId, int $status = ModelWorkflowState::STATUS_SUCCESS): array
    {
        $states = [];
        foreach ($this->getWorkflowIds($assetId) as $workflowId) {
            $states[] = $this->endWorkflow($workflowId, $status);
        }
        $this->assertNotEmpty($states);

        return $states;
    }

    private function endWorkflow(string $workflowId, int $status = ModelWorkflowState::STATUS_SUCCESS): ModelWorkflowState
    {
        $state = $this->getStateRepository()->getWorkflowState($workflowId);
        $state->setStatus($status);
        $state->setEndedAt(new MicroDateTime());
        $this->dispatchUpdate($state);

        return $state;
    }

    /**
     * Persists the state, then notifies it, as the orchestrator does.
     */
    private function dispatchUpdate(ModelWorkflowState $state): void
    {
        $this->getStateRepository()->persistWorkflowState($state);
        self::getContainer()->get('event_dispatcher')->dispatch(new WorkflowUpdateEvent($state));
    }
}
