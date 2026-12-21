<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Platform;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\MessengerBundle\Transport\TestTransport;
use Alchemy\Workflow\Event\WorkflowEvent;
use Alchemy\Workflow\State\Repository\StateRepositoryInterface;
use Alchemy\Workflow\State\WorkflowState as ModelWorkflowState;
use App\Consumer\Handler\IngestNextWorkspaceAsset;
use App\Consumer\Handler\IngestNextWorkspaceAssetHandler;
use App\Consumer\Handler\RunOperationTask;
use App\Consumer\WorkerQueue;
use App\Entity\Admin\OperationTask;
use App\Entity\Admin\OperationTaskItem;
use App\Entity\Workflow\WorkflowState;
use App\OperationTask\OperationTaskManager;
use App\OperationTask\OperationTaskPusher;
use App\OperationTask\Task\IngestWorkspaceAssetsTask;
use App\Service\Asset\WorkspaceAssetIngester;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\InterceptedTransports;
use App\Tests\Functional\OperationTask\OperationTaskEventsTrait;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Admin operation tasks (/operation-tasks): long running maintenance jobs
 * (reindexation, attribute migrations…) run by the "task" queue.
 */
final class OperationTaskTest extends AbstractDataboxTestCase
{
    use OperationTaskEventsTrait;

    private const array WORKFLOW_QUEUES = [
        WorkerQueue::P2,
        WorkerQueue::HEAVY,
        WorkerQueue::HEAVY_LOW,
        WorkerQueue::BULK,
        WorkerQueue::BULK_HEAVY,
        WorkerQueue::BULK_HEAVY_LOW,
    ];

    /**
     * @return array<string, string>
     */
    private function headers(?string $userId): array
    {
        return null === $userId ? [] : [
            'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor($userId),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function createTask(string $name, array $payload = [], int $status = OperationTask::STATUS_PENDING, string $createdAt = 'now'): OperationTask
    {
        $em = self::getEntityManager();
        $task = new OperationTask();
        $task->setTask($name);
        $task->setPayload($payload);
        $task->setStatus($status);
        $task->setOwnerId(KeycloakClientTestMock::ADMIN_UID);
        $em->persist($task);
        $em->flush();

        // Pin the creation date (the listing is sorted on it)
        $em->getConnection()->update('operation_task', [
            'created_at' => new \DateTimeImmutable($createdAt)->format('Y-m-d H:i:s'),
        ], ['id' => $task->getId()]);

        return $task;
    }

    /**
     * @return iterable<string, array{string|null, string, string, int}>
     */
    public static function getForbiddenCalls(): iterable
    {
        yield 'anonymous list' => [null, 'GET', '/operation-tasks', 401];
        yield 'anonymous create' => [null, 'POST', '/operation-tasks', 401];
        yield 'user list' => [KeycloakClientTestMock::USER_UID, 'GET', '/operation-tasks', 403];
        yield 'user create' => [KeycloakClientTestMock::USER_UID, 'POST', '/operation-tasks', 403];
    }

    #[DataProvider('getForbiddenCalls')]
    public function testOperationTasksAreReservedToAdmins(?string $userId, string $method, string $uri, int $expectedCode): void
    {
        static::createClient()->request($method, $uri, [
            'headers' => $this->headers($userId),
            ...('POST' === $method ? ['json' => ['task' => 'index_assets']] : []),
        ]);

        $this->assertResponseStatusCodeSame($expectedCode);
        $this->assertSame(0, self::getEntityManager()->getRepository(OperationTask::class)->count([]));
    }

    public function testAUserCannotReadATask(): void
    {
        $task = $this->createTask('index_assets');

        static::createClient()->request('GET', '/operation-tasks/'.$task->getId(), [
            'headers' => $this->headers(KeycloakClientTestMock::USER_UID),
        ]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testAdminsListTheTasksMostRecentFirst(): void
    {
        $old = $this->createTask('index_assets', createdAt: '-2 days');
        $recent = $this->createTask('recompute_initial_values', ['definitionId' => 'x'], OperationTask::STATUS_COMPLETED, '-1 hour');

        $response = static::createClient()->request('GET', '/operation-tasks', [
            'headers' => $this->headers(KeycloakClientTestMock::ADMIN_UID),
        ]);

        $this->assertResponseIsSuccessful();
        $data = $response->toArray();
        $this->assertSame(2, $data['totalItems']);
        $this->assertSame([$recent->getId(), $old->getId()], array_column($data['member'], 'id'));
        $this->assertSame('recompute_initial_values', $data['member'][0]['task']);
        $this->assertSame(OperationTask::STATUS_COMPLETED, $data['member'][0]['status']);
        $this->assertSame(['definitionId' => 'x'], $data['member'][0]['payload']);
    }

    public function testAdminsReadATask(): void
    {
        $task = $this->createTask('index_assets', ['workspaceId' => 'ws']);

        $response = static::createClient()->request('GET', '/operation-tasks/'.$task->getId(), [
            'headers' => $this->headers(KeycloakClientTestMock::ADMIN_UID),
        ]);

        $this->assertResponseIsSuccessful();
        $data = $response->toArray();
        $this->assertSame('index_assets', $data['task']);
        $this->assertSame(OperationTask::STATUS_PENDING, $data['status']);
        $this->assertSame(['workspaceId' => 'ws'], $data['payload']);
    }

    public function testAWorkspaceIngestionCountsItsWorkflowsByStatus(): void
    {
        $task = $this->createTask(IngestWorkspaceAssetsTask::NAME, ['workspaceId' => 'ws'], OperationTask::STATUS_IN_PROGRESS);
        $otherTask = $this->createTask(IngestWorkspaceAssetsTask::NAME, ['workspaceId' => 'ws'], OperationTask::STATUS_IN_PROGRESS, '-1 hour');
        foreach ([
            ModelWorkflowState::STATUS_STARTED,
            ModelWorkflowState::STATUS_STARTED,
            ModelWorkflowState::STATUS_SUCCESS,
            ModelWorkflowState::STATUS_FAILURE,
        ] as $status) {
            $this->createWorkflow($task->getId(), $status);
        }
        $this->createWorkflow($otherTask->getId(), ModelWorkflowState::STATUS_CANCELLED);
        $this->createWorkflow(null, ModelWorkflowState::STATUS_SUCCESS);
        $indexTask = $this->createTask('index_assets', createdAt: '-2 hours');

        $client = static::createClient();
        $data = $client->request('GET', '/operation-tasks/'.$task->getId(), [
            'headers' => $this->headers(KeycloakClientTestMock::ADMIN_UID),
        ])->toArray();
        $this->assertSame(['started' => 2, 'success' => 1, 'failure' => 1, 'cancelled' => 0], $data['workflowCounts']);

        $data = $client->request('GET', '/operation-tasks/'.$otherTask->getId(), [
            'headers' => $this->headers(KeycloakClientTestMock::ADMIN_UID),
        ])->toArray();
        $this->assertSame(['started' => 0, 'success' => 0, 'failure' => 0, 'cancelled' => 1], $data['workflowCounts']);

        // Not for the other tasks
        $data = $client->request('GET', '/operation-tasks/'.$indexTask->getId(), [
            'headers' => $this->headers(KeycloakClientTestMock::ADMIN_UID),
        ])->toArray();
        $this->assertArrayNotHasKey('workflowCounts', $data);

        // Never in the list
        $data = $client->request('GET', '/operation-tasks', [
            'headers' => $this->headers(KeycloakClientTestMock::ADMIN_UID),
        ])->toArray();
        $this->assertCount(3, $data['member']);
        foreach ($data['member'] as $item) {
            $this->assertArrayNotHasKey('workflowCounts', $item);
        }
    }

    private function createWorkflow(?string $taskId, int $status): void
    {
        /** @var StateRepositoryInterface $stateRepository */
        $stateRepository = self::getService(StateRepositoryInterface::class);
        $state = new ModelWorkflowState(
            $stateRepository,
            'test',
            new WorkflowEvent('test'),
            null,
            null !== $taskId ? [WorkspaceAssetIngester::CONTEXT_OPERATION_TASK_ID => $taskId] : [],
        );
        $state->setStatus($status);
        $stateRepository->persistWorkflowState($state);
    }

    public function testUnknownTaskIs404(): void
    {
        static::createClient()->request('GET', '/operation-tasks/00000000-0000-4000-8000-000000000000', [
            'headers' => $this->headers(KeycloakClientTestMock::ADMIN_UID),
        ]);

        $this->assertResponseStatusCodeSame(404);
    }

    public function testCreatingATaskQueuesItsRun(): void
    {
        $client = static::createClient();
        /** @var TestTransport $transport */
        $transport = static::getContainer()->get('messenger.transport.task');
        $queue = $transport->intercept();

        $response = $client->request('POST', '/operation-tasks', [
            'headers' => $this->headers(KeycloakClientTestMock::ADMIN_UID),
            'json' => [
                'task' => 'index_assets',
                'payload' => ['workspaceId' => 'some-workspace'],
            ],
        ]);

        $this->assertResponseStatusCodeSame(201);
        $data = $response->toArray();
        $this->assertSame('index_assets', $data['task']);
        $this->assertSame(OperationTask::STATUS_PENDING, $data['status']);

        $task = self::getEntityManager()->find(OperationTask::class, $data['id']);
        $this->assertSame(KeycloakClientTestMock::ADMIN_UID, $task->getOwnerId());
        $this->assertSame(['workspaceId' => 'some-workspace'], $task->getPayload());

        $messages = array_map(fn ($envelope) => $envelope->getMessage(), $queue->getSent());
        $this->assertCount(1, $messages);
        $this->assertInstanceOf(RunOperationTask::class, $messages[0]);
        $this->assertSame($data['id'], $messages[0]->id);
    }

    public function testTheTaskNameIsRequired(): void
    {
        $response = static::createClient()->request('POST', '/operation-tasks', [
            'headers' => $this->headers(KeycloakClientTestMock::ADMIN_UID),
            'json' => ['payload' => []],
        ]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('task', $response->toArray(false)['violations'][0]['propertyPath']);
    }

    public function testThePayloadIsValidatedByTheTask(): void
    {
        $response = static::createClient()->request('POST', '/operation-tasks', [
            'headers' => $this->headers(KeycloakClientTestMock::ADMIN_UID),
            'json' => [
                'task' => 'switch_attribute_locales',
                'payload' => ['definitionId' => 'def', 'fromLocale' => 'fr'],
            ],
        ]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertSame('toLocale is required', $response->toArray(false)['description']);
        $this->assertSame(0, self::getEntityManager()->getRepository(OperationTask::class)->count([]));
    }

    public function testAnUnknownTaskIsRejected(): void
    {
        static::createClient()->request('POST', '/operation-tasks', [
            'headers' => $this->headers(KeycloakClientTestMock::ADMIN_UID),
            'json' => ['task' => 'format_hard_drive'],
        ]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertSame(0, self::getEntityManager()->getRepository(OperationTask::class)->count([]));
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function getCancellableStatuses(): iterable
    {
        yield 'pending' => [OperationTask::STATUS_PENDING];
        yield 'in progress' => [OperationTask::STATUS_IN_PROGRESS];
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function getTerminatedStatuses(): iterable
    {
        yield 'completed' => [OperationTask::STATUS_COMPLETED];
        yield 'failed' => [OperationTask::STATUS_FAILED];
        yield 'cancelled' => [OperationTask::STATUS_CANCELLED];
    }

    /**
     * @return array<string, mixed>
     */
    private function cancel(string $id, ?string $userId = KeycloakClientTestMock::ADMIN_UID): array
    {
        $client = static::createClient();
        static::getContainer()->set(OperationTaskPusher::class, $this->createTaskPusher());

        return $client->request('POST', '/operation-tasks/'.$id.'/cancel', [
            'headers' => $this->headers($userId),
            'json' => [],
        ])->toArray(false);
    }

    private function delete(string $id, ?string $userId = KeycloakClientTestMock::ADMIN_UID): void
    {
        static::createClient()->request('DELETE', '/operation-tasks/'.$id, [
            'headers' => $this->headers($userId),
        ]);
    }

    private function findTask(string $id): ?OperationTask
    {
        $em = self::getEntityManager();
        $em->clear();

        return $em->find(OperationTask::class, $id);
    }

    #[DataProvider('getCancellableStatuses')]
    public function testAdminsCancelAPendingOrRunningTask(int $status): void
    {
        $task = $this->createTask('index_assets', status: $status);

        $data = $this->cancel($task->getId());

        $this->assertResponseStatusCodeSame(200);
        $this->assertSame(OperationTask::STATUS_CANCELLED, $data['status']);
        $this->assertNotEmpty($data['endedAt']);
        $this->assertArrayNotHasKey('cancellable', $data);
        $this->assertArrayNotHasKey('terminated', $data);

        $task = $this->findTask($task->getId());
        $this->assertSame(OperationTask::STATUS_CANCELLED, $task->getStatus());
        $this->assertNotNull($task->getEndedAt());
        $this->assertSame([
            ['status', ['status' => OperationTask::STATUS_CANCELLED]],
        ], $this->getTaskEvents($task->getId()));
    }

    public function testCancellingAWorkspaceIngestionCancelsItsRunningWorkflows(): void
    {
        $workspace = $this->createWorkspace();
        $asset = $this->createAsset(['workspace' => $workspace]);
        // No workflow job runs: the workflows stay started
        InterceptedTransports::intercept(self::getContainer(), ...self::WORKFLOW_QUEUES);
        $task = $this->createTask(IngestWorkspaceAssetsTask::NAME, ['workspaceId' => $workspace->getId()]);
        self::getService(OperationTaskManager::class)->handleTask($task);
        self::getService(IngestNextWorkspaceAssetHandler::class)(new IngestNextWorkspaceAsset($task->getId()));
        $taskWorkflows = $this->getWorkflowIds($asset->getId());
        $this->assertNotEmpty($taskWorkflows);
        // Started by someone else on the same asset
        self::getService(WorkspaceAssetIngester::class)->ingestAsset($asset, KeycloakClientTestMock::USER_UID);
        $otherWorkflows = array_diff($this->getWorkflowIds($asset->getId()), $taskWorkflows);
        $this->assertNotEmpty($otherWorkflows);

        $client = static::createClient();
        $queues = InterceptedTransports::intercept(static::getContainer(), ...self::WORKFLOW_QUEUES);
        $queues->reset();
        $data = $client->request('POST', '/operation-tasks/'.$task->getId().'/cancel', [
            'headers' => $this->headers(KeycloakClientTestMock::ADMIN_UID),
            'json' => [],
        ])->toArray(false);

        $this->assertResponseStatusCodeSame(200);
        $this->assertSame(OperationTask::STATUS_CANCELLED, $data['status']);
        // The workflows of the task only
        $this->assertSame([
            'started' => 0,
            'success' => 0,
            'failure' => 0,
            'cancelled' => count($taskWorkflows),
        ], $data['workflowCounts']);
        $em = self::getEntityManager();
        $em->clear();
        foreach ($taskWorkflows as $id) {
            $this->assertSame(ModelWorkflowState::STATUS_CANCELLED, $em->find(WorkflowState::class, $id)->getStatus());
        }
        foreach ($otherWorkflows as $id) {
            $this->assertSame(ModelWorkflowState::STATUS_STARTED, $em->find(WorkflowState::class, $id)->getStatus());
        }
        $this->assertSame([], array_filter(
            $queues->getSent(),
            static fn ($envelope): bool => $envelope->getMessage() instanceof IngestNextWorkspaceAsset,
        ), 'no asset is started any more');
        $this->assertSame(1, $em->getRepository(OperationTaskItem::class)->count(['task' => $task->getId()]));
        $this->assertSame(OperationTask::STATUS_CANCELLED, $this->findTask($task->getId())->getStatus());
    }

    /**
     * @return string[]
     */
    private function getWorkflowIds(string $assetId): array
    {
        return array_map(
            static fn (WorkflowState $workflow): string => $workflow->getId(),
            self::getEntityManager()->getRepository(WorkflowState::class)->findBy(['asset' => $assetId]),
        );
    }

    #[DataProvider('getTerminatedStatuses')]
    public function testATerminatedTaskCannotBeCancelled(int $status): void
    {
        $task = $this->createTask('index_assets', status: $status);

        $this->cancel($task->getId());

        $this->assertResponseStatusCodeSame(409);
        $task = $this->findTask($task->getId());
        $this->assertSame($status, $task->getStatus());
        $this->assertNull($task->getEndedAt());
        $this->assertSame([], $this->getTaskEvents($task->getId()));
    }

    public function testCancellingAnUnknownTaskIs404(): void
    {
        $this->cancel('00000000-0000-4000-8000-000000000000');

        $this->assertResponseStatusCodeSame(404);
    }

    #[DataProvider('getTerminatedStatuses')]
    public function testAdminsDeleteATerminatedTask(int $status): void
    {
        $task = $this->createTask('index_assets', status: $status);

        $this->delete($task->getId());

        $this->assertResponseStatusCodeSame(204);
        $this->assertNull($this->findTask($task->getId()));
    }

    #[DataProvider('getCancellableStatuses')]
    public function testAPendingOrRunningTaskCannotBeDeleted(int $status): void
    {
        $task = $this->createTask('index_assets', status: $status);

        $this->delete($task->getId());

        $this->assertResponseStatusCodeSame(409);
        $this->assertNotNull($this->findTask($task->getId()));
    }

    /**
     * @return iterable<string, array{string|null, string, int, int}>
     */
    public static function getForbiddenTaskActions(): iterable
    {
        yield 'anonymous cancel' => [null, 'cancel', OperationTask::STATUS_IN_PROGRESS, 401];
        yield 'user cancel' => [KeycloakClientTestMock::USER_UID, 'cancel', OperationTask::STATUS_IN_PROGRESS, 403];
        yield 'anonymous delete' => [null, 'delete', OperationTask::STATUS_COMPLETED, 401];
        yield 'user delete' => [KeycloakClientTestMock::USER_UID, 'delete', OperationTask::STATUS_COMPLETED, 403];
    }

    #[DataProvider('getForbiddenTaskActions')]
    public function testCancellingAndDeletingAreReservedToAdmins(?string $userId, string $action, int $status, int $expectedCode): void
    {
        $task = $this->createTask('index_assets', status: $status);

        'cancel' === $action ? $this->cancel($task->getId(), $userId) : $this->delete($task->getId(), $userId);

        $this->assertResponseStatusCodeSame($expectedCode);
        $task = $this->findTask($task->getId());
        $this->assertNotNull($task);
        $this->assertSame($status, $task->getStatus());
    }
}
