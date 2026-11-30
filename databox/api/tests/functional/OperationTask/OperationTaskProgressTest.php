<?php

declare(strict_types=1);

namespace App\Tests\Functional\OperationTask;

use App\Consumer\Handler\IngestWorkspaceAsset;
use App\Consumer\Handler\IngestWorkspaceAssetHandler;
use App\Entity\Admin\OperationTask;
use App\OperationTask\OperationTaskProgress;
use App\Tests\Functional\AbstractDataboxTestCase;
use Ramsey\Uuid\Uuid;

class OperationTaskProgressTest extends AbstractDataboxTestCase
{
    private function createRunningTask(int $itemTotal): string
    {
        $em = self::getEntityManager();
        $task = new OperationTask();
        $task->setOwnerId('custom_owner');
        $task->setTask('ingest_workspace_assets');
        $task->setStatus(OperationTask::STATUS_IN_PROGRESS);
        $em->persist($task);
        $em->flush();

        $progress = self::getService(OperationTaskProgress::class);
        $progress->init($task->getId());
        $progress->setItemTotal($task->getId(), $itemTotal);
        $em->clear();

        return $task->getId();
    }

    private function findTask(string $id): OperationTask
    {
        $em = self::getEntityManager();
        $em->clear();

        return $em->find(OperationTask::class, $id);
    }

    public function testAFlushDoesNotOverwriteConcurrentIncrements(): void
    {
        $taskId = $this->createRunningTask(2);
        $em = self::getEntityManager();
        $em->find(OperationTask::class, $taskId);

        // Another worker processes an item meanwhile
        self::getService(OperationTaskProgress::class)->increment($taskId);

        $em->flush();

        $this->assertSame(1, $this->findTask($taskId)->getProgress());
    }

    public function testTheLastItemCompletesTheTask(): void
    {
        $taskId = $this->createRunningTask(2);
        $em = self::getEntityManager();
        $handler = self::getService(IngestWorkspaceAssetHandler::class);

        $handler(new IngestWorkspaceAsset($taskId, Uuid::uuid4()->toString()));
        $em->flush();
        $handler(new IngestWorkspaceAsset($taskId, Uuid::uuid4()->toString()));

        $task = $this->findTask($taskId);
        $this->assertSame(2, $task->getProgress());
        $this->assertSame(OperationTask::STATUS_COMPLETED, $task->getStatus());
    }

    public function testAnItemOfATaskCancelledAfterTheWorkerLoadedItIsDropped(): void
    {
        $taskId = $this->createRunningTask(2);
        $em = self::getEntityManager();
        $handler = self::getService(IngestWorkspaceAssetHandler::class);

        $handler(new IngestWorkspaceAsset($taskId, Uuid::uuid4()->toString()));
        $em->getConnection()->update('operation_task', [
            'status' => OperationTask::STATUS_CANCELLED,
        ], ['id' => $taskId]);
        $handler(new IngestWorkspaceAsset($taskId, Uuid::uuid4()->toString()));

        $task = $this->findTask($taskId);
        $this->assertSame(1, $task->getProgress());
        $this->assertSame(OperationTask::STATUS_CANCELLED, $task->getStatus());
    }
}
