<?php

declare(strict_types=1);

namespace Alchemy\Workflow;

use Alchemy\Workflow\Date\MicroDateTime;
use Alchemy\Workflow\Event\WorkflowEvent;
use Alchemy\Workflow\Listener\WorkflowUpdateEvent;
use Alchemy\Workflow\Model\Job;
use Alchemy\Workflow\Model\Workflow;
use Alchemy\Workflow\Planner\Plan;
use Alchemy\Workflow\Planner\WorkflowPlanner;
use Alchemy\Workflow\Repository\WorkflowRepositoryInterface;
use Alchemy\Workflow\State\Inputs;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\Repository\LockAwareStateRepositoryInterface;
use Alchemy\Workflow\State\Repository\StateRepositoryInterface;
use Alchemy\Workflow\State\Repository\TransactionalStateRepositoryInterface;
use Alchemy\Workflow\State\WorkflowState;
use Alchemy\Workflow\Trigger\JobQueueResolver;
use Alchemy\Workflow\Trigger\JobQueueResolverInterface;
use Alchemy\Workflow\Trigger\JobTrigger;
use Alchemy\Workflow\Trigger\JobTriggerInterface;
use Alchemy\Workflow\Validator\EventValidatorInterface;
use Psr\EventDispatcher\EventDispatcherInterface;

final class WorkflowOrchestrator
{
    /**
     * @var JobTrigger[]
     */
    private array $workflowsToTrigger = [];

    /**
     * Workflows whose status changed, notified once the state is committed:
     * a listener reading the state back must not see the previous one.
     *
     * @var array<string, WorkflowState>
     */
    private array $updatedWorkflows = [];

    private readonly JobQueueResolverInterface $queueResolver;

    public function __construct(
        private readonly WorkflowRepositoryInterface $workflowRepository,
        private readonly StateRepositoryInterface $stateRepository,
        private readonly JobTriggerInterface $trigger,
        private readonly EventValidatorInterface $eventValidator,
        private readonly EventDispatcherInterface $eventDispatcher,
        ?JobQueueResolverInterface $queueResolver = null,
    ) {
        $this->queueResolver = $queueResolver ?? new JobQueueResolver();
    }

    /**
     * @return int The number of triggered workflows
     */
    public function dispatchEvent(WorkflowEvent $event, array $context = []): int
    {
        $workflows = $this->workflowRepository->getWorkflowsByEvent($event);
        foreach ($workflows as $workflow) {
            $this->validateEvent($event, $workflow);
        }

        $i = 0;
        foreach ($workflows as $workflow) {
            $this->startWorkflow($workflow->getName(), $event, $context);
            ++$i;
        }

        return $i;
    }

    private function validateEvent(WorkflowEvent $event, Workflow $workflow): void
    {
        foreach ($workflow->getOn() as $e => $on) {
            if ($e === $event->getName()) {
                $this->eventValidator->validateEvent($on, $event);

                return;
            }
        }
    }

    public function startWorkflow(string $workflowName, ?WorkflowEvent $event = null, array $context = []): WorkflowState
    {
        $workflowState = new WorkflowState(
            $this->stateRepository,
            $workflowName,
            $event,
            null,
            $context
        );

        $this->stateRepository->persistWorkflowState($workflowState);
        $this->notifyWorkflowUpdate($workflowState);

        $this->doContinueWorkflow($workflowState);

        $this->flush();

        return $workflowState;
    }

    public function cancelWorkflow(string $workflowId): void
    {
        $this->wrapInTransaction(function () use ($workflowId): void {
            if ($this->stateRepository instanceof LockAwareStateRepositoryInterface) {
                $this->stateRepository->acquireWorkflowLock($workflowId);
            }

            $workflowState = $this->stateRepository->getWorkflowState($workflowId);

            if (null !== $workflowState->getEndedAt()) {
                return;
            }

            if (WorkflowState::STATUS_FAILURE === $workflowState->getStatus()) {
                return;
            }

            $workflowState->setCancelledAt(new MicroDateTime());
            $workflowState->setStatus(WorkflowState::STATUS_CANCELLED);

            $workflow = $this->loadWorkflowByName($workflowState->getWorkflowName(), $workflowState->getEvent());

            foreach ($workflow->getJobIds() as $jobId) {
                $jobState = $this->stateRepository->getLastJobState($workflowId, $jobId);
                if (null !== $jobState && in_array($jobState->getStatus(), [
                    JobState::STATUS_TRIGGERED,
                    JobState::STATUS_RUNNING,
                    JobState::STATUS_RETRYING,
                ], true)) {
                    $jobState->setStatus(JobState::STATUS_CANCELLED);
                    $this->stateRepository->persistJobState($jobState);
                }
            }

            $this->stateRepository->persistWorkflowState($workflowState);
            $this->notifyWorkflowUpdate($workflowState);

            if ($this->stateRepository instanceof LockAwareStateRepositoryInterface) {
                $this->stateRepository->releaseWorkflowLock($workflowId);
            }
        });

        $this->flush();
    }

    public function continueWorkflow(string $workflowId): void
    {
        $this->wrapInTransaction(function () use ($workflowId): void {
            if ($this->stateRepository instanceof LockAwareStateRepositoryInterface) {
                $this->stateRepository->acquireWorkflowLock($workflowId);
            }

            $workflowState = $this->stateRepository->getWorkflowState($workflowId);
            if ($workflowState->isCancelled()) {
                return;
            }

            $this->doContinueWorkflow($workflowState);

            if ($this->stateRepository instanceof LockAwareStateRepositoryInterface) {
                $this->stateRepository->releaseWorkflowLock($workflowId);
            }
        });

        $this->flush();
    }

    private function wrapInTransaction(callable $callback): mixed
    {
        try {
            if ($this->stateRepository instanceof TransactionalStateRepositoryInterface) {
                return $this->stateRepository->transactional($callback);
            }

            return $callback();
        } catch (\Throwable $e) {
            $this->updatedWorkflows = [];

            throw $e;
        }
    }

    private function doContinueWorkflow(WorkflowState $workflowState): void
    {
        $event = $workflowState->getEvent();
        $planner = new WorkflowPlanner([$this->loadWorkflowByName($workflowState->getWorkflowName(), $workflowState->getEvent())]);
        $plan = null === $event ? $planner->planAll() : $planner->planEvent($event);

        [$nextJob, $workflowEndStatus] = $this->getNextJob($plan, $workflowState);
        if (null !== $nextJob) {
            $continue = $this->trigger->shouldContinue();

            do {
                $this->triggerJob($workflowState, $nextJob);

                if ($continue) {
                    [$nextJob, $workflowEndStatus] = $this->getNextJob($plan, $workflowState);
                    if (null === $nextJob) {
                        $continue = false;
                    }
                }
            } while ($continue);
        }

        if (null !== $workflowEndStatus) {
            $workflowState->setEndedAt(new MicroDateTime());
            $workflowState->setStatus($workflowEndStatus);
            $this->stateRepository->persistWorkflowState($workflowState);
            $this->notifyWorkflowUpdate($workflowState);
        }
    }

    public function retryFailedJobs(string $workflowId, ?string $jobIdFilter = null): void
    {
        $this->rerunJobs($workflowId, $jobIdFilter, [
            JobState::STATUS_FAILURE,
            JobState::STATUS_ERROR,
        ]);
    }

    /**
     * Continue a job from outside (i.e. a controller)
     * after a $context->retainJob().
     */
    public function continueJob(string $workflowId, string $jobId, ?array $jobInputs = null): void
    {
        $this->rerunJobs($workflowId, $jobId, [
            JobState::STATUS_RUNNING,
        ], $jobInputs);
    }

    public function rerunJobs(string $workflowId, ?string $jobIdFilter = null, ?array $expectedStatuses = null, ?array $jobInputs = null): void
    {
        $this->wrapInTransaction(function () use ($workflowId, $jobIdFilter, $expectedStatuses, $jobInputs): void {
            $this->doRerunJobs(
                $workflowId,
                $jobIdFilter,
                null === $expectedStatuses ? null : static fn (JobState $jobState): bool => in_array($jobState->getStatus(), $expectedStatuses, true),
                $jobInputs,
            );
        });

        $this->flush();
    }

    /**
     * Runs again the jobs that failed with a transient error after their last automatic attempt.
     *
     * @return int The number of jobs run again
     */
    public function retryRetryableJobs(string $workflowId): int
    {
        $count = $this->wrapInTransaction(fn (): int => $this->doRerunJobs(
            $workflowId,
            null,
            static fn (JobState $jobState): bool => JobState::STATUS_FAILURE === $jobState->getStatus() && true === $jobState->isRetryable(),
            null,
        ));

        $this->flush();

        return $count;
    }

    /**
     * The job of a workflow run, as planned for its event.
     *
     * @return Job|null null when the workflow or the job no longer exists (e.g. its integration was disabled since)
     */
    public function findJob(string $workflowId, string $jobId): ?Job
    {
        $workflowState = $this->stateRepository->getWorkflowState($workflowId);
        $event = $workflowState->getEvent();
        $workflow = $this->workflowRepository->loadWorkflowByName($workflowState->getWorkflowName(), $event);
        if (null === $workflow) {
            return null;
        }

        $planner = new WorkflowPlanner([$workflow]);
        $plan = null === $event ? $planner->planAll() : $planner->planEvent($event);

        try {
            return $plan->getJob($jobId);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param (\Closure(JobState): bool)|null $jobStateFilter Selects the jobs by their last state; null for any job having one
     *
     * @return int The number of jobs run again
     */
    private function doRerunJobs(string $workflowId, ?string $jobIdFilter, ?\Closure $jobStateFilter, ?array $jobInputs): int
    {
        if ($this->stateRepository instanceof LockAwareStateRepositoryInterface) {
            $this->stateRepository->acquireWorkflowLock($workflowId);
        }

        $workflowState = $this->stateRepository->getWorkflowState($workflowId);

        $event = $workflowState->getEvent();

        $planner = new WorkflowPlanner([$this->loadWorkflowByName($workflowState->getWorkflowName(), $workflowState->getEvent())]);
        $plan = null === $event ? $planner->planAll() : $planner->planEvent($event);

        $jobsToTrigger = [];

        foreach ($plan->getStages() as $stage) {
            foreach ($stage->getRuns() as $run) {
                $job = $run->getJob();
                $jobId = $job->getId();

                if (null !== $jobIdFilter && $jobIdFilter !== $jobId) {
                    continue;
                }

                $jobState = $this->stateRepository->getLastJobState($workflowId, $jobId);
                if (null !== $jobState && (null === $jobStateFilter || $jobStateFilter($jobState))) {
                    if (!$job->isDisabled()) {
                        $jobsToTrigger[] = $job;
                    }
                }

                if (null !== $jobIdFilter) {
                    break 2;
                }
            }
        }

        if (!empty($jobsToTrigger)) {
            $workflowState->setStatus(WorkflowState::STATUS_STARTED);
            $this->stateRepository->persistWorkflowState($workflowState);
            $this->notifyWorkflowUpdate($workflowState);

            $jobInputs['rerun'] = true;
            foreach ($jobsToTrigger as $job) {
                $this->triggerJob($workflowState, $job, $jobInputs);
            }
        }

        if ($this->stateRepository instanceof LockAwareStateRepositoryInterface) {
            $this->stateRepository->releaseWorkflowLock($workflowId);
        }

        return count($jobsToTrigger);
    }

    private function loadWorkflowByName(string $name, ?WorkflowEvent $event): Workflow
    {
        $workflow = $this->workflowRepository->loadWorkflowByName($name, $event);
        if (null === $workflow) {
            throw new \RuntimeException(sprintf('Workflow "%s" not found', $name));
        }

        return $workflow;
    }

    /**
     * @return array{?Job, ?int} [the next job, the workflow end status]
     */
    private function getNextJob(Plan $plan, WorkflowState $state): array
    {
        $satisfiedNeeds = [];
        $hasFailedJob = false;

        $workflowComplete = true;
        foreach ($plan->getStages() as $stage) {
            $stageComplete = true;

            foreach ($stage->getRuns() as $run) {
                $job = $run->getJob();
                $jobId = $job->getId();

                if ($job->isDisabled()) {
                    continue;
                }

                $jobState = $this->stateRepository->getLastJobState($state->getId(), $jobId);
                if (null === $jobState) {
                    if ($this->satisfiesAllNeeds($satisfiedNeeds, $job)) {
                        return [$job, null];
                    }
                    continue;

                }

                $status = $jobState->getStatus();
                if (JobState::STATUS_SUCCESS === $status
                    || (JobState::STATUS_SKIPPED === $status && $job->isContinueOnSkip())) {
                    $satisfiedNeeds[$jobId] = true;
                }

                if (JobState::STATUS_FAILURE === $jobState->getStatus()) {
                    $hasFailedJob = true;
                    if (!$job->isContinueOnError()) {
                        return [null, WorkflowState::STATUS_FAILURE];
                    }
                }

                if (!in_array($jobState->getStatus(), [
                    JobState::STATUS_SUCCESS,
                    JobState::STATUS_SKIPPED,
                    JobState::STATUS_FAILURE,
                ], true)) {
                    $stageComplete = false;
                }
            }

            if (!$stageComplete) {
                $workflowComplete = false;
            }
        }

        return $workflowComplete ? [null, $hasFailedJob ? WorkflowState::STATUS_FAILURE : WorkflowState::STATUS_SUCCESS] : [null, null];
    }

    /**
     * @param array<string, true> $satisfiedNeeds
     */
    private function satisfiesAllNeeds(array $satisfiedNeeds, Job $job): bool
    {
        foreach ($job->getNeeds() as $need) {
            if (!isset($satisfiedNeeds[$need])) {
                return false;
            }
        }

        return true;
    }

    private function triggerJob(WorkflowState $workflowState, Job $job, ?array $jobInputs = null): void
    {
        $workflowId = $workflowState->getId();
        $jobId = $job->getId();

        $jobState = $this->stateRepository->createJobState($workflowId, $jobId);
        if (null !== $jobInputs) {
            $inputs = $jobState->getInputs() ?? new Inputs();
            $jobState->setInputs($inputs->mergeWith($jobInputs));
        }
        $this->stateRepository->persistJobState($jobState);

        $jobTrigger = new JobTrigger(
            $workflowId,
            $jobId,
            $jobState->getId(),
            $this->queueResolver->resolveQueue($workflowState, $job),
        );
        if ($this->trigger->isSynchronous()) {
            $this->trigger->triggerJob($jobTrigger);
        } else {
            $this->workflowsToTrigger[] = $jobTrigger;
        }
    }

    private function notifyWorkflowUpdate(WorkflowState $workflowState): void
    {
        $this->updatedWorkflows[$workflowState->getId()] = $workflowState;
    }

    private function flush(): void
    {
        $updatedWorkflows = $this->updatedWorkflows;
        $this->updatedWorkflows = [];
        foreach ($updatedWorkflows as $workflowState) {
            $this->eventDispatcher->dispatch(new WorkflowUpdateEvent($workflowState));
        }

        $jobsToTrigger = $this->workflowsToTrigger;
        $this->workflowsToTrigger = [];
        foreach ($jobsToTrigger as $jobTrigger) {
            $this->trigger->triggerJob($jobTrigger);
        }
    }
}
