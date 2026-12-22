<?php

declare(strict_types=1);

namespace Alchemy\Workflow\Tests\Message;

use Alchemy\Workflow\Exception\JobRetryException;
use Alchemy\Workflow\Message\JobConsumer;
use Alchemy\Workflow\Message\JobConsumerHandler;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\Repository\StateRepositoryInterface;
use Alchemy\Workflow\State\WorkflowState;
use Alchemy\Workflow\Tests\AbstractWorkflowTestCase;
use Alchemy\Workflow\Tests\Action\FlakyAction;
use Alchemy\Workflow\Tests\Action\TransientError;
use Alchemy\Workflow\Tests\Trigger\QueuedJobTrigger;
use Alchemy\Workflow\Trigger\JobTrigger;
use Alchemy\Workflow\WorkflowOrchestrator;
use PHPUnit\Framework\Attributes\DataProvider;

class JobConsumerHandlerTest extends AbstractWorkflowTestCase
{
    private const string TRANSPORT = 'p2';

    private JobConsumerHandler $handler;
    private WorkflowOrchestrator $orchestrator;
    private StateRepositoryInterface $stateRepository;
    private QueuedJobTrigger $trigger;

    /**
     * @var array<string, JobConsumer> the message of each job, as first triggered, by job ID
     */
    private array $messages = [];

    public function testTransientErrorPutsTheJobInRetrying(): void
    {
        $workflowId = $this->start([new TransientError('Storage unavailable')]);

        $exception = $this->deliver('flaky');

        $this->assertInstanceOf(JobRetryException::class, $exception);
        $this->assertInstanceOf(TransientError::class, $exception->getPrevious());
        $state = $this->lastState($workflowId, 'flaky');
        $this->assertSame(JobState::STATUS_RETRYING, $state->getStatus());
        $this->assertTrue($state->isRetryable());
        $this->assertSame(1, $state->getAttempt());
        $this->assertStringContainsString('Storage unavailable', $state->getErrors()[0]);
        $this->assertNull($this->workflow($workflowId)->getEndedAt());
    }

    public function testRedeliveryRunsANewAttempt(): void
    {
        $workflowId = $this->start([new TransientError('Storage unavailable')]);
        $this->assertNotNull($this->deliver('flaky'));

        $this->assertNull($this->deliver('flaky'));

        $states = $this->stateRepository->getJobStates($workflowId, 'flaky');
        $this->assertCount(2, $states);
        [$first, $second] = $states;
        $this->assertSame(JobState::STATUS_FAILURE, $first->getStatus());
        $this->assertTrue($first->isRetryable());
        $this->assertSame($second->getId(), $first->getRetriedBy());
        $this->assertSame(JobState::STATUS_SUCCESS, $second->getStatus());
        $this->assertSame(2, $second->getAttempt());
        $this->assertSame(1, $second->getNumber());
        $this->assertNull($second->isRetryable());

        $this->consumeAll();
        $this->assertSame(WorkflowState::STATUS_SUCCESS, $this->workflow($workflowId)->getStatus());
    }

    public function testRedeliveryOfARetriedAttemptFollowsTheChain(): void
    {
        $workflowId = $this->start([new TransientError('first'), new TransientError('second')]);
        $this->assertNotNull($this->deliver('flaky'));
        $exception = $this->deliver('flaky');
        $this->assertNotNull($exception);
        $this->assertSame($this->lastState($workflowId, 'flaky')->getId(), $exception->getJobStateId());

        // The message still refers to the first attempt
        $this->assertNull($this->deliver('flaky'));

        $states = $this->stateRepository->getJobStates($workflowId, 'flaky');
        $this->assertSame([1, 2, 3], array_map(static fn (JobState $s): int => $s->getAttempt(), $states));
        $this->assertSame(
            [JobState::STATUS_FAILURE, JobState::STATUS_FAILURE, JobState::STATUS_SUCCESS],
            array_map(static fn (JobState $s): int => $s->getStatus(), $states),
        );
    }

    public function testFinalErrorFailsTheJob(): void
    {
        $workflowId = $this->start([new \LogicException('Unsupported file')]);

        $this->assertNull($this->deliver('flaky'));
        $this->consumeAll();

        $state = $this->lastState($workflowId, 'flaky');
        $this->assertSame(JobState::STATUS_FAILURE, $state->getStatus());
        $this->assertFalse($state->isRetryable());
        $this->assertCount(1, $this->stateRepository->getJobStates($workflowId, 'flaky'));
        $this->assertSame(WorkflowState::STATUS_FAILURE, $this->workflow($workflowId)->getStatus());
    }

    public function testInterruptedJobIsRetried(): void
    {
        $workflowId = $this->start();
        $this->markRunning($workflowId, 'flaky');

        $exception = $this->deliver('flaky');

        $this->assertNotNull($exception);
        $state = $this->lastState($workflowId, 'flaky');
        $this->assertSame(JobState::STATUS_RETRYING, $state->getStatus());
        $this->assertTrue($state->isRetryable());
        $this->assertSame([JobConsumerHandler::INTERRUPTED_ERROR], $state->getErrors());

        $this->assertNull($this->deliver('flaky'));
        $this->assertSame(JobState::STATUS_SUCCESS, $this->lastState($workflowId, 'flaky')->getStatus());
        $this->assertSame(2, $this->lastState($workflowId, 'flaky')->getAttempt());
    }

    public function testInterruptedJobFailsWhenItIsNotToBeRetriedOnInterruption(): void
    {
        $workflowId = $this->start(fixture: 'retry-no-interruption.yaml', workflowName: 'Retry without interruption');
        $this->markRunning($workflowId, 'flaky');

        $this->assertNull($this->deliver('flaky'));

        $state = $this->lastState($workflowId, 'flaky');
        $this->assertSame(JobState::STATUS_FAILURE, $state->getStatus());
        $this->assertTrue($state->isRetryable());
        $this->assertSame([JobConsumerHandler::INTERRUPTED_ERROR], $state->getErrors());
        $this->assertSame(WorkflowState::STATUS_FAILURE, $this->workflow($workflowId)->getStatus());
    }

    public function testRetainedJobIsLeftRunning(): void
    {
        $workflowId = $this->start();
        $state = $this->markRunning($workflowId, 'flaky');
        $state->setRetained(true);
        $this->stateRepository->persistJobState($state);

        $this->assertNull($this->deliver('flaky'));

        $state = $this->lastState($workflowId, 'flaky');
        $this->assertSame(JobState::STATUS_RUNNING, $state->getStatus());
        $this->assertSame([], $state->getErrors());
    }

    public function testRedeliveredSuccessStaysASuccess(): void
    {
        $workflowId = $this->start();
        $this->assertNull($this->deliver('flaky'));

        $this->assertNull($this->deliver('flaky'));

        $this->assertCount(1, $this->stateRepository->getJobStates($workflowId, 'flaky'));
        $this->assertSame(JobState::STATUS_SUCCESS, $this->lastState($workflowId, 'flaky')->getStatus());
        $this->consumeAll();
        $this->assertSame(WorkflowState::STATUS_SUCCESS, $this->workflow($workflowId)->getStatus());
    }

    public function testRedeliveredSuccessContinuesTheWorkflow(): void
    {
        $workflowId = $this->start();
        $this->deliver('other');
        // The job succeeded, but its worker stopped before the workflow could go on
        $flaky = $this->stateRepository->getLastJobState($workflowId, 'flaky');
        $flaky->setStatus(JobState::STATUS_SUCCESS);
        $this->stateRepository->persistJobState($flaky);
        $this->assertNull($this->stateRepository->getLastJobState($workflowId, 'after'));

        $this->assertNull($this->deliver('flaky'));

        $this->assertSame(JobState::STATUS_TRIGGERED, $this->lastState($workflowId, 'after')->getStatus());
    }

    #[DataProvider('getSynchronousTransports')]
    public function testTransientErrorIsNotRetriedWithoutAsynchronousTransport(?string $transportName): void
    {
        $workflowId = $this->start([new TransientError('Storage unavailable')]);

        $this->assertNull($this->deliver('flaky', $transportName));

        $state = $this->lastState($workflowId, 'flaky');
        $this->assertSame(JobState::STATUS_FAILURE, $state->getStatus());
        $this->assertTrue($state->isRetryable());
    }

    public static function getSynchronousTransports(): array
    {
        return [
            'no transport' => [null],
            'sync' => ['sync'],
        ];
    }

    public function testJobEndingWhileAnotherIsRetryingDoesNotEndTheWorkflow(): void
    {
        $workflowId = $this->start([new TransientError('Storage unavailable')]);
        $this->assertNotNull($this->deliver('flaky'));

        $this->assertNull($this->deliver('other'));

        $workflow = $this->workflow($workflowId);
        $this->assertNull($workflow->getEndedAt());
        $this->assertSame(WorkflowState::STATUS_STARTED, $workflow->getStatus());

        $this->assertNull($this->deliver('flaky'));
        $this->assertNull($this->deliver('after'));
        $this->assertSame(WorkflowState::STATUS_SUCCESS, $this->workflow($workflowId)->getStatus());
    }

    public function testManualRerunReplacesTheRetryingAttempt(): void
    {
        $workflowId = $this->start([new TransientError('Storage unavailable')]);
        $this->assertNotNull($this->deliver('flaky'));
        $retrying = $this->lastState($workflowId, 'flaky');

        $this->orchestrator->rerunJobs($workflowId, 'flaky');
        $rerun = $this->lastState($workflowId, 'flaky');
        $this->assertSame(1, $rerun->getAttempt());

        $this->assertNull($this->deliver('flaky'));

        $this->assertSame(JobState::STATUS_CANCELLED, $retrying->getStatus());
        $this->assertCount(2, $this->stateRepository->getJobStates($workflowId, 'flaky'));
        $this->assertSame(JobState::STATUS_TRIGGERED, $this->lastState($workflowId, 'flaky')->getStatus());
    }

    public function testCancelledWorkflowCancelsTheRetryingJob(): void
    {
        $workflowId = $this->start([new TransientError('Storage unavailable')]);
        $this->assertNotNull($this->deliver('flaky'));

        $this->orchestrator->cancelWorkflow($workflowId);

        $this->assertSame(JobState::STATUS_CANCELLED, $this->lastState($workflowId, 'flaky')->getStatus());
        $this->assertNull($this->deliver('flaky'));
        $this->assertCount(1, $this->stateRepository->getJobStates($workflowId, 'flaky'));
    }

    public function testInterruptedJobFailsWhenItLeftTheWorkflow(): void
    {
        $workflowId = $this->start();
        $state = $this->stateRepository->createJobState($workflowId, 'removed');
        $state->setStatus(JobState::STATUS_RUNNING);
        $this->stateRepository->persistJobState($state);
        $this->messages['removed'] = new JobConsumer($workflowId, 'removed', $state->getId());

        $this->assertNull($this->deliver('removed'));

        $state = $this->lastState($workflowId, 'removed');
        $this->assertSame(JobState::STATUS_FAILURE, $state->getStatus());
        $this->assertTrue($state->isRetryable());
        $this->assertSame([JobConsumerHandler::INTERRUPTED_ERROR], $state->getErrors());
    }

    /**
     * @param list<\Throwable> $errors The errors of the successive runs of the "flaky" job
     */
    private function start(array $errors = [], string $fixture = 'retry.yaml', string $workflowName = 'Retry'): string
    {
        [$this->orchestrator, $this->stateRepository, , $runner, $jobStateManager, $this->trigger] = $this->createOrchestrator(
            [$fixture],
            null,
            actions: [FlakyAction::class => new FlakyAction($errors)],
            asynchronous: true,
        );
        $this->handler = new JobConsumerHandler($runner, $this->orchestrator, $jobStateManager);

        $workflowId = $this->orchestrator->startWorkflow($workflowName)->getId();
        $this->queueTriggered();

        return $workflowId;
    }

    /**
     * Delivers the message of a job as first triggered, as a redelivery of Messenger does.
     */
    private function deliver(string $jobId, ?string $transportName = self::TRANSPORT): ?JobRetryException
    {
        try {
            ($this->handler)($this->messages[$jobId], 0, $transportName);

            return null;
        } catch (JobRetryException $e) {
            return $e;
        } finally {
            $this->queueTriggered();
        }
    }

    private function consumeAll(): void
    {
        $delivered = [];
        do {
            $pending = array_diff_key($this->messages, $delivered);
            foreach ($pending as $jobId => $message) {
                $delivered[$jobId] = true;
                $this->deliver($jobId);
            }
        } while (!empty($pending));
    }

    private function queueTriggered(): void
    {
        while (null !== $jobTrigger = $this->trigger->shift()) {
            $this->messages[$jobTrigger->getJobId()] = self::createMessage($jobTrigger);
        }
    }

    private static function createMessage(JobTrigger $jobTrigger): JobConsumer
    {
        return new JobConsumer($jobTrigger->getWorkflowId(), $jobTrigger->getJobId(), $jobTrigger->getJobStateId());
    }

    private function markRunning(string $workflowId, string $jobId): JobState
    {
        $state = $this->lastState($workflowId, $jobId);
        $state->setStatus(JobState::STATUS_RUNNING);
        $this->stateRepository->persistJobState($state);

        return $state;
    }

    private function lastState(string $workflowId, string $jobId): JobState
    {
        $state = $this->stateRepository->getLastJobState($workflowId, $jobId);
        $this->assertNotNull($state);

        return $state;
    }

    private function workflow(string $workflowId): WorkflowState
    {
        return $this->stateRepository->getWorkflowState($workflowId);
    }
}
