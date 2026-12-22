<?php

namespace Alchemy\Workflow\Message;

use Alchemy\Workflow\Date\MicroDateTime;
use Alchemy\Workflow\Exception\JobRetryException;
use Alchemy\Workflow\Exception\WorkflowStateNotFoundException;
use Alchemy\Workflow\Executor\JobStateManager;
use Alchemy\Workflow\Runner\RunnerInterface;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\Trigger\JobTrigger;
use Alchemy\Workflow\WorkflowOrchestrator;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Decides from the state of the job, not from the retry count of the message: the message comes back
 * after a transient failure (retried by Messenger) or after its worker was stopped (redelivered by the transport).
 */
#[AsMessageHandler]
final readonly class JobConsumerHandler
{
    public const string INTERRUPTED_ERROR = 'Job interrupted';

    private const string RUN = 'run';
    private const string CONTINUE = 'continue';
    private const string RETRY = 'retry';
    private const string NOTHING = 'nothing';

    /**
     * The transport name of a message handled in the dispatching process, which cannot be redelivered.
     */
    private const string SYNC_TRANSPORT = 'sync';

    private LoggerInterface $logger;

    public function __construct(
        private RunnerInterface $runner,
        private WorkflowOrchestrator $orchestrator,
        private JobStateManager $jobStateManager,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * @param string|null $transportName The transport the message was received on, "sync" when it is handled
     *                                   in the process that dispatched it
     *
     * @throws JobRetryException for Messenger to redeliver the message, once the job is in the "retrying" status
     */
    public function __invoke(JobConsumer $message, int $retryCount = 0, ?string $transportName = null): void
    {
        $workflowId = $message->getWorkflowId();
        $retryable = null !== $transportName && self::SYNC_TRANSPORT !== $transportName;

        try {
            /** @var array{string, ?JobState} $decision */
            $decision = $this->jobStateManager->wrapInTransaction(fn (): array => $this->decide($message, $retryable));
            [$action, $jobState] = $decision;

            $this->jobStateManager->flushEvents();

            switch ($action) {
                case self::NOTHING:
                    return;
                case self::RETRY:
                    throw new JobRetryException($workflowId, $jobState->getId());
                case self::RUN:
                    $this->runner->run(new JobTrigger(
                        $workflowId,
                        $jobState->getJobId(),
                        $jobState->getId(),
                        retryable: $retryable,
                    ));
                    break;
            }

            $this->orchestrator->continueWorkflow($workflowId);
        } catch (WorkflowStateNotFoundException $e) {
            // Workflow states are cascade-deleted with their subject (e.g. asset removal)
            // while job messages may still be queued: retrying cannot help.
            $this->logger->warning(sprintf('Workflow "%s" no longer exists, skipping job "%s": %s', $workflowId, $message->getJobId(), $e->getMessage()));
        }
    }

    /**
     * @return array{string, ?JobState} The action to take after the transaction, and the state it applies to
     */
    private function decide(JobConsumer $message, bool $retryable): array
    {
        $workflowId = $message->getWorkflowId();
        $jobState = $this->jobStateManager->acquireLastAttemptLock($workflowId, $message->getJobStateId());
        if (null === $jobState) {
            // The workflow (and its job states) was removed meanwhile.
            $this->logger->warning(sprintf('Job state "%s" of workflow "%s" not found, skipping', $message->getJobStateId(), $workflowId));

            return [self::NOTHING, null];
        }

        $status = $jobState->getStatus();

        if (in_array($status, [JobState::STATUS_RUNNING, JobState::STATUS_RETRYING], true)
            && !$this->isLastJobState($jobState)) {
            // Rerun by hand meanwhile: the newer run replaces this one.
            $jobState->setStatus(JobState::STATUS_CANCELLED);
            $this->jobStateManager->persistJobState($jobState);

            return [self::NOTHING, null];
        }

        switch ($status) {
            case JobState::STATUS_TRIGGERED:
                // Never started (e.g. an error occurred before), or a new attempt not run yet
                return [self::RUN, $jobState];
            case JobState::STATUS_CANCELLED:
                return [self::NOTHING, null];
            case JobState::STATUS_RUNNING:
                if ($jobState->isRetained()) {
                    // Waits to be continued from outside
                    return [self::NOTHING, null];
                }

                return $this->interrupt($jobState, $retryable);
            case JobState::STATUS_RETRYING:
                return [self::RUN, $this->createNextAttempt($jobState)];
            default:
                // Ended: the workflow may not have been continued after it (e.g. an error occurred meanwhile)
                return [self::CONTINUE, $jobState];
        }
    }

    /**
     * @return array{string, ?JobState}
     */
    private function interrupt(JobState $jobState, bool $retryable): array
    {
        $this->logger->warning(sprintf('Job "%s" (state "%s") of workflow "%s" was interrupted', $jobState->getJobId(), $jobState->getId(), $jobState->getWorkflowId()));

        $jobState->addError(self::INTERRUPTED_ERROR);
        $jobState->setRetryable(true);
        $jobState->setEndedAt(new MicroDateTime());

        // A job no longer in the workflow is not run again: it fails, so that the workflow can end
        if ($retryable && true === $this->orchestrator->findJob($jobState->getWorkflowId(), $jobState->getJobId())?->isRetryOnInterruption()) {
            $jobState->setStatus(JobState::STATUS_RETRYING);
            $this->jobStateManager->persistJobState($jobState);

            return [self::RETRY, $jobState];
        }

        $jobState->setStatus(JobState::STATUS_FAILURE);
        $this->jobStateManager->persistJobState($jobState);

        return [self::CONTINUE, $jobState];
    }

    private function createNextAttempt(JobState $previous): JobState
    {
        $workflowId = $previous->getWorkflowId();

        $next = $this->jobStateManager->createJobState($workflowId, $previous->getJobId());
        $next->setInputs($previous->getInputs());
        $next->setAttempt($previous->getAttempt() + 1);
        $this->jobStateManager->persistJobState($next, releaseLock: false);

        $previous->setStatus(JobState::STATUS_FAILURE);
        $previous->setRetryable(true);
        $previous->setRetriedBy($next->getId());
        $this->jobStateManager->persistJobState($previous);

        $this->logger->info(sprintf('Job "%s" of workflow "%s": attempt #%d', $previous->getJobId(), $workflowId, $next->getAttempt()));

        return $next;
    }

    private function isLastJobState(JobState $jobState): bool
    {
        $last = $this->jobStateManager->getLastJobState($jobState->getWorkflowId(), $jobState->getJobId());

        return null === $last || $last->getId() === $jobState->getId();
    }
}
