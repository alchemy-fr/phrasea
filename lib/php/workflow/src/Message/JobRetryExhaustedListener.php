<?php

namespace Alchemy\Workflow\Message;

use Alchemy\Workflow\Exception\WorkflowStateNotFoundException;
use Alchemy\Workflow\Executor\JobStateManager;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\WorkflowOrchestrator;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

/**
 * Fails the job for good once Messenger gives up redelivering its message: the last attempt keeps
 * its transient error ("retryable"), so that it can be retried later.
 *
 * Runs after the listener of Messenger that decides whether the message is retried (priority 100).
 */
#[AsEventListener(event: WorkerMessageFailedEvent::class, priority: 10)]
final readonly class JobRetryExhaustedListener
{
    private LoggerInterface $logger;

    public function __construct(
        private WorkflowOrchestrator $orchestrator,
        private JobStateManager $jobStateManager,
        ?LoggerInterface $logger = null,
    ) {
        $this->logger = $logger ?? new NullLogger();
    }

    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        if ($event->willRetry()) {
            return;
        }

        $message = $event->getEnvelope()->getMessage();
        if (!$message instanceof JobConsumer) {
            return;
        }

        $workflowId = $message->getWorkflowId();

        try {
            $failed = $this->jobStateManager->wrapInTransaction(function () use ($message, $workflowId): bool {
                $jobState = $this->jobStateManager->acquireLastAttemptLock($workflowId, $message->getJobStateId());
                if (null === $jobState || JobState::STATUS_RETRYING !== $jobState->getStatus()) {
                    return false;
                }

                $jobState->setStatus(JobState::STATUS_FAILURE);
                $jobState->setRetryable(true);
                $this->jobStateManager->persistJobState($jobState);

                $this->logger->warning(sprintf('Job "%s" of workflow "%s" failed after %d attempts', $jobState->getJobId(), $workflowId, $jobState->getAttempt()));

                return true;
            });

            $this->jobStateManager->flushEvents();

            if ($failed) {
                $this->orchestrator->continueWorkflow($workflowId);
            }
        } catch (WorkflowStateNotFoundException) {
            // Removed along with its subject meanwhile
        }
    }
}
