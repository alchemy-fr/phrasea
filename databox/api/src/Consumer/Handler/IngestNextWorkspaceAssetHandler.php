<?php

declare(strict_types=1);

namespace App\Consumer\Handler;

use App\Entity\Admin\OperationTask;
use App\OperationTask\WorkspaceIngestDriver;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class IngestNextWorkspaceAssetHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private WorkspaceIngestDriver $driver,
    ) {
    }

    public function __invoke(IngestNextWorkspaceAsset $message): void
    {
        $task = $this->em->find(OperationTask::class, $message->taskId);
        if (null !== $task) {
            // The worker's entity manager outlives messages: read the current status
            $this->em->refresh($task);
        }
        if (OperationTask::STATUS_IN_PROGRESS !== $task?->getStatus()) {
            // Task is gone or no longer running: start nothing.
            return;
        }

        $this->driver->startNext($message->taskId);
    }
}
