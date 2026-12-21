<?php

namespace Alchemy\Workflow\Executor;

use Alchemy\Workflow\Listener\JobUpdateEvent;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\Repository\LockAwareStateRepositoryInterface;
use Alchemy\Workflow\State\Repository\StateRepositoryInterface;
use Alchemy\Workflow\State\Repository\TransactionalStateRepositoryInterface;
use Psr\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\EventDispatcher\EventDispatcher;

final class JobStateManager
{
    /**
     * @var JobUpdateEvent[]
     */
    private array $eventsToDispatch = [];

    private readonly EventDispatcherInterface $eventDispatcher;

    public function __construct(
        private readonly StateRepositoryInterface $stateRepository,
        ?EventDispatcherInterface $eventDispatcher = null,
    ) {
        $this->eventDispatcher = $eventDispatcher ?? new EventDispatcher();
    }

    public function acquireJobLock(string $workflowId, string $jobStateId): void
    {
        if ($this->stateRepository instanceof LockAwareStateRepositoryInterface) {
            $this->stateRepository->acquireJobLock($workflowId, $jobStateId);
        }
    }

    public function getJobState(string $workflowId, string $jobStateId): ?JobState
    {
        return $this->stateRepository->getJobState($workflowId, $jobStateId);
    }

    /**
     * Locks and returns the last automatic attempt of a job state: a redelivered job message
     * still refers to the first attempt, whose next ones are chained by their "retriedBy".
     */
    public function acquireLastAttemptLock(string $workflowId, string $jobStateId): ?JobState
    {
        $this->acquireJobLock($workflowId, $jobStateId);
        $state = $this->getJobState($workflowId, $jobStateId);

        $seen = [$jobStateId => true];
        while (null !== $state && null !== ($next = $state->getRetriedBy()) && !isset($seen[$next])) {
            $seen[$next] = true;
            $this->acquireJobLock($workflowId, $next);
            if (null === $nextState = $this->getJobState($workflowId, $next)) {
                break;
            }

            $state = $nextState;
        }

        return $state;
    }

    public function getLastJobState(string $workflowId, string $jobId): ?JobState
    {
        return $this->stateRepository->getLastJobState($workflowId, $jobId);
    }

    public function createJobState(string $workflowId, string $jobId): JobState
    {
        return $this->stateRepository->createJobState($workflowId, $jobId);
    }

    public function releaseJobLock(string $workflowId, string $jobStateId): void
    {
        if ($this->stateRepository instanceof LockAwareStateRepositoryInterface) {
            $this->stateRepository->releaseJobLock($workflowId, $jobStateId);
        }
    }

    public function persistJobState(JobState $jobState, bool $releaseLock = true): void
    {
        $this->stateRepository->persistJobState($jobState);

        if ($releaseLock) {
            $this->releaseJobLock($jobState->getWorkflowId(), $jobState->getId());
        }

        $this->dispatchEvent(new JobUpdateEvent($jobState->getWorkflowId(), $jobState->getJobId(), $jobState->getId(), $jobState->getStatus()));
    }

    private function dispatchEvent(JobUpdateEvent $event): void
    {
        if ($this->stateRepository instanceof TransactionalStateRepositoryInterface) {
            $this->eventsToDispatch[] = $event;
        } else {
            $this->eventDispatcher->dispatch($event);
        }
    }

    public function wrapInTransaction(callable $callback): mixed
    {
        if ($this->stateRepository instanceof TransactionalStateRepositoryInterface) {
            return $this->stateRepository->transactional($callback);
        }

        return $callback();
    }

    public function flushEvents(): void
    {
        $events = $this->eventsToDispatch;
        $this->eventsToDispatch = [];
        foreach ($events as $event) {
            $this->eventDispatcher->dispatch($event);
        }
    }
}
