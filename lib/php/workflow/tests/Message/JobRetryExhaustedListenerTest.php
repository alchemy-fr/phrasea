<?php

declare(strict_types=1);

namespace Alchemy\Workflow\Tests\Message;

use Alchemy\Workflow\Exception\JobRetryException;
use Alchemy\Workflow\Message\JobConsumer;
use Alchemy\Workflow\Message\JobConsumerHandler;
use Alchemy\Workflow\Message\JobRetryExhaustedListener;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\WorkflowState;
use Alchemy\Workflow\Tests\AbstractWorkflowTestCase;
use Alchemy\Workflow\Tests\Action\FlakyAction;
use Alchemy\Workflow\Tests\Action\TransientError;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

class JobRetryExhaustedListenerTest extends AbstractWorkflowTestCase
{
    #[DataProvider('getRetries')]
    public function testRetryingJobFailsOnceMessengerGivesUp(bool $willRetry, int $expectedStatus, ?int $expectedWorkflowStatus): void
    {
        [$orchestrator, $stateRepository, , $runner, $jobStateManager, $trigger] = $this->createOrchestrator(
            ['retry.yaml'],
            null,
            actions: [FlakyAction::class => new FlakyAction([new TransientError('first'), new TransientError('second')])],
            asynchronous: true,
        );
        $handler = new JobConsumerHandler($runner, $orchestrator, $jobStateManager);
        $listener = new JobRetryExhaustedListener($orchestrator, $jobStateManager);

        $workflowId = $orchestrator->startWorkflow('Retry')->getId();
        $messages = [];
        while (null !== $jobTrigger = $trigger->shift()) {
            $messages[$jobTrigger->getJobId()] = new JobConsumer($workflowId, $jobTrigger->getJobId(), $jobTrigger->getJobStateId());
        }
        $handler($messages['other'], 0, 'p2');

        $exception = null;
        foreach ([0, 1] as $retryCount) {
            try {
                $handler($messages['flaky'], $retryCount, 'p2');
                $this->fail('The job should be retried');
            } catch (JobRetryException $exception) {
            }
        }

        $event = new WorkerMessageFailedEvent(new Envelope($messages['flaky']), 'p2', $exception);
        if ($willRetry) {
            $event->setForRetry();
        }
        $listener($event);

        $state = $stateRepository->getLastJobState($workflowId, 'flaky');
        $this->assertSame(2, $state->getAttempt());
        $this->assertSame($expectedStatus, $state->getStatus());
        $this->assertTrue($state->isRetryable());
        $this->assertSame($expectedWorkflowStatus ?? WorkflowState::STATUS_STARTED, $stateRepository->getWorkflowState($workflowId)->getStatus());
        if (null === $expectedWorkflowStatus) {
            $this->assertNull($stateRepository->getWorkflowState($workflowId)->getEndedAt());
        }
    }

    public static function getRetries(): array
    {
        return [
            'retries exhausted' => [false, JobState::STATUS_FAILURE, WorkflowState::STATUS_FAILURE],
            'retried again' => [true, JobState::STATUS_RETRYING, null],
        ];
    }

    public function testOtherMessagesAreIgnored(): void
    {
        [$orchestrator, , , , $jobStateManager] = $this->createOrchestrator(['retry.yaml'], null, asynchronous: true);
        $listener = new JobRetryExhaustedListener($orchestrator, $jobStateManager);

        $listener(new WorkerMessageFailedEvent(new Envelope(new \stdClass()), 'p2', new \RuntimeException()));

        $this->addToAssertionCount(1);
    }
}
