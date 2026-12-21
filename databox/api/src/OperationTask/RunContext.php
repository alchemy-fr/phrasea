<?php

namespace App\OperationTask;

use App\Entity\Admin\OperationTask;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Helper\Helper;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

final class RunContext
{
    private ProgressBar $progressBar;
    private bool $completionDeferred = false;

    public function __construct(
        private OperationTask $taskEntity,
        private EntityManagerInterface $em,
        private OperationTaskPusher $pusher,
        private BufferedOutput $output,
        private OutputInterface $progressBarOutput,
    ) {
        $this->progressBar = new ProgressBar($this->progressBarOutput);
    }

    public function getTaskId(): string
    {
        return $this->taskEntity->getId();
    }

    public function getStartedAt(): \DateTimeImmutable
    {
        return $this->taskEntity->getStartedAt() ?? new \DateTimeImmutable();
    }

    /**
     * Signal that the task fans out its work over asynchronous sub-messages:
     * the manager must not mark it COMPLETED, its sub-messages will.
     */
    public function deferCompletion(): void
    {
        $this->completionDeferred = true;
    }

    public function isCompletionDeferred(): bool
    {
        return $this->completionDeferred;
    }

    public function start(int $total): void
    {
        $this->progressBar->start($total);

        $this->reload();
        $this->taskEntity->setProgress(0);
        $this->taskEntity->setItemTotal($total);
        $this->flush();
        $this->pusher->progress($this->taskEntity->getId());
    }

    public function advance(int $step = 1): void
    {
        $this->progressBar->advance($step);
        $this->updateState();
    }

    public function finish(): void
    {
        $this->progressBar->finish();
        $this->updateState();
    }

    private function updateState(): void
    {
        $this->reload();
        $this->taskEntity->appendOutput($this->output->fetch());
        $this->taskEntity->setEstimated(Helper::formatTime($this->progressBar->getEstimated(), 2));
        $this->taskEntity->setRemaining(Helper::formatTime($this->progressBar->getRemaining(), 2));
        $this->taskEntity->setProgress($this->progressBar->getProgress());
        $this->flush();
        $this->pusher->progress($this->taskEntity->getId());
    }

    private function reload(): void
    {
        $this->taskEntity = OperationTaskManager::reloadTask($this->em, $this->taskEntity);
    }

    public function getOutput(): OutputInterface
    {
        return $this->output;
    }

    private function flush(): void
    {
        $this->em->persist($this->taskEntity);
        $this->em->flush();
    }

    public function getProgressBar(): ProgressBar
    {
        return $this->progressBar;
    }
}
