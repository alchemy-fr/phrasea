<?php

declare(strict_types=1);

namespace App\Tests\Functional\OperationTask;

use App\Entity\Admin\OperationTask;
use App\OperationTask\OperationTaskProgress;
use App\Tests\Functional\AbstractDataboxTestCase;

class OperationTaskProgressTest extends AbstractDataboxTestCase
{
    use OperationTaskEventsTrait;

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

    private function createProgress(): OperationTaskProgress
    {
        return new OperationTaskProgress(self::getEntityManager(), $this->createTaskPusher());
    }

    public function testTheLastItemCompletesTheTask(): void
    {
        $taskId = $this->createRunningTask(2);
        $progress = $this->createProgress();

        $progress->increment($taskId);
        $progress->finalizeIfComplete($taskId);
        $this->assertSame(OperationTask::STATUS_IN_PROGRESS, $this->findTask($taskId)->getStatus());

        $progress->increment($taskId);
        $progress->finalizeIfComplete($taskId);

        $task = $this->findTask($taskId);
        $this->assertSame(2, $task->getProgress());
        $this->assertSame(OperationTask::STATUS_COMPLETED, $task->getStatus());

        // Already completed
        $progress->finalizeIfComplete($taskId);

        $this->assertSame([
            ['progress', []],
            ['status', ['status' => OperationTask::STATUS_COMPLETED]],
        ], $this->getTaskEvents($taskId));
    }

    public function testACancelledTaskIsNotCompleted(): void
    {
        $taskId = $this->createRunningTask(1);
        $progress = $this->createProgress();
        self::getEntityManager()->getConnection()->update('operation_task', [
            'status' => OperationTask::STATUS_CANCELLED,
        ], ['id' => $taskId]);

        $progress->increment($taskId);
        $progress->finalizeIfComplete($taskId);

        $task = $this->findTask($taskId);
        $this->assertSame(1, $task->getProgress());
        $this->assertSame(OperationTask::STATUS_CANCELLED, $task->getStatus());
        $this->assertSame([['progress', []]], $this->getTaskEvents($taskId));
    }
}
