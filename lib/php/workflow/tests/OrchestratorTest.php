<?php

declare(strict_types=1);

namespace Alchemy\Workflow\Tests;

use Alchemy\Workflow\Event\WorkflowEvent;
use Alchemy\Workflow\Executor\EnvContainer;
use Alchemy\Workflow\Message\JobConsumer;
use Alchemy\Workflow\Message\JobConsumerHandler;
use Alchemy\Workflow\Model\Job;
use Alchemy\Workflow\Repository\WorkflowRepositoryInterface;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\WorkflowState;
use Alchemy\Workflow\Tests\Action\FlakyAction;
use Alchemy\Workflow\Tests\Action\RefusingAction;
use Alchemy\Workflow\Tests\Action\SkippingAction;
use Alchemy\Workflow\Tests\Action\TransientError;
use Alchemy\Workflow\Tests\Repository\EventRecordingWorkflowRepository;
use Alchemy\Workflow\Tests\Trigger\QueuedJobTrigger;
use Alchemy\Workflow\Trigger\JobQueueResolverInterface;
use Psr\Log\LogLevel;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;

class OrchestratorTest extends AbstractWorkflowTestCase
{
    public function testEndToEndEchoerWorkflow(): void
    {
        $output = new BufferedOutput();
        [$orchestrator, $stateRepository] = $this->createOrchestrator([
            'echoer.yaml',
        ], null, $output);

        $output->setVerbosity(OutputInterface::VERBOSITY_VERBOSE);
        $workflowState = $orchestrator->startWorkflow('Echo something');

        $this->assertNull($workflowState->getEvent());
        $this->assertEquals(<<<'EOF'
Running job intro
Running step 0
+ echo "intro"
intro
Running job content
Running step 0
+ echo "content"
content
Running job content_bis
Running step 0
+ echo "content_bis"
content_bis
Running job outro
Running step 0
+ echo "outro".str_repeat('!', 2);
outro!!
EOF, $output->fetch());

        $this->assertJobResultsStates([
            'intro' => JobState::STATUS_SUCCESS,
            'never-called' => JobState::STATUS_SKIPPED,
            'content' => JobState::STATUS_SUCCESS,
            'content_bis' => JobState::STATUS_SUCCESS,
            'outro' => JobState::STATUS_SUCCESS,
        ], $stateRepository, $workflowState->getId());
    }

    public function testSkippedNeedOnlyLetsItsDependentsRunWithContinueOnSkip(): void
    {
        [$orchestrator, $stateRepository] = $this->createOrchestrator([
            'continue-on-skip.yaml',
        ], null);

        $workflowState = $orchestrator->startWorkflow('Continue on skip');

        $this->assertJobResultsStates([
            'optional' => JobState::STATUS_SKIPPED,
            'after_optional' => JobState::STATUS_SUCCESS,
            'blocking' => JobState::STATUS_SKIPPED,
            'after_blocking' => null,
        ], $stateRepository, $workflowState->getId());
    }

    public function testSkippedJobsHaveAReason(): void
    {
        [$orchestrator, $stateRepository] = $this->createOrchestrator([
            'skip-reasons.yaml',
        ], null, actions: [
            SkippingAction::class => new SkippingAction(),
        ]);

        $workflowState = $orchestrator->startWorkflow('Skip reasons');

        $expected = [
            'by_if_callable' => SkippingAction::IF_REASON,
            'by_if_expression' => 'Condition not met: env.WF_TEST == "bar"',
            'by_exception' => SkippingAction::EXCEPTION_REASON,
        ];
        foreach ($expected as $jobId => $reason) {
            $jobState = $stateRepository->getLastJobState($workflowState->getId(), $jobId);
            $this->assertSame(JobState::STATUS_SKIPPED, $jobState->getStatus(), $jobId);
            $this->assertSame($reason, $jobState->getSkipReason(), $jobId);
            $this->assertSame([], $jobState->getErrors(), $jobId);
        }

        $jobState = unserialize(serialize($stateRepository->getLastJobState($workflowState->getId(), 'by_exception')));
        $this->assertSame(SkippingAction::EXCEPTION_REASON, $jobState->getSkipReason());
    }

    public function testRefusedJobFailsWithItsReasonAsAWarning(): void
    {
        [$orchestrator, $stateRepository, $logger] = $this->createOrchestrator([
            'refusal.yaml',
        ], null, actions: [
            RefusingAction::class => new RefusingAction(),
        ]);

        $workflowState = $orchestrator->startWorkflow('Refusal');

        $jobState = $stateRepository->getLastJobState($workflowState->getId(), 'refused');
        $this->assertSame(JobState::STATUS_FAILURE, $jobState->getStatus());
        $this->assertSame([RefusingAction::REASON], $jobState->getErrors());
        $this->assertNull($jobState->getSkipReason());

        $this->assertTrue($logger->hasRecordThatContains(RefusingAction::REASON, LogLevel::WARNING));
        $this->assertFalse($logger->hasRecords(LogLevel::ERROR));
    }

    public function testEndToEndEchoerComplexWorkflow(): void
    {
        $output = new BufferedOutput();
        [$orchestrator, $stateRepository] = $this->createOrchestrator([
            'echoer-complex.yaml',
        ], null, $output, new EnvContainer([
            'WF_TEST' => 'off',
        ]));

        $output->setVerbosity(OutputInterface::VERBOSITY_VERBOSE);
        $workflowState = $orchestrator->startWorkflow('Echo something complex');

        $this->assertNull($workflowState->getEvent());
        $this->assertEquals(<<<'EOF'
Running job intro
Running step 0
+ echo "intro"
intro
Running job content
Running step 0
+ echo "content"
content
Running job content_bis
Running step first
+ echo "content_bis"
content_bis
Running job outro
Running step 0
+ echo "outro".str_repeat('bar', 2);
outrobarbar
EOF, $output->fetch());

        $this->assertEquals(WorkflowState::STATUS_SUCCESS, $workflowState->getStatus());
        $this->assertJobResultsStates([
            'intro' => JobState::STATUS_SUCCESS,
            'never-called' => JobState::STATUS_SKIPPED,
            'content' => JobState::STATUS_SUCCESS,
            'content_bis' => JobState::STATUS_SUCCESS,
            'outro' => JobState::STATUS_SUCCESS,
        ], $stateRepository, $workflowState->getId());

        $contentBisState = $stateRepository->getLastJobState($workflowState->getId(), 'content_bis');
        $this->assertEquals([
            'foo' => 'bar',
            'duration' => $contentBisState->getSteps()['first']->getDuration(),
        ], $contentBisState->getOutputs()->getArrayCopy());
    }

    public function testEndToEndEchoerComplexWorkflowWithNeverCalledJob(): void
    {
        $output = new BufferedOutput();
        [$orchestrator, $stateRepository] = $this->createOrchestrator([
            'echoer-complex.yaml',
        ], null, $output);

        $output->setVerbosity(OutputInterface::VERBOSITY_VERBOSE);
        $workflowState = $orchestrator->startWorkflow('Echo something complex');

        $this->assertEquals(WorkflowState::STATUS_FAILURE, $workflowState->getStatus());
        $this->assertJobResultsStates([
            'intro' => JobState::STATUS_SUCCESS,
            'never-called' => JobState::STATUS_FAILURE,
            'content' => null,
            'content_bis' => null,
            'outro' => null,
        ], $stateRepository, $workflowState->getId());
    }

    public function testJobsAreTriggeredOnTheirQueue(): void
    {
        [$orchestrator, , , $runner, $jobStateManager, $trigger] = $this->createOrchestrator(['queues.yaml'], null, asynchronous: true);
        $handler = new JobConsumerHandler($runner, $orchestrator, $jobStateManager);

        $orchestrator->startWorkflow('Queues');

        $this->assertSame(['download' => 'heavy', 'notify' => null], $this->consumeQueues($trigger, $handler));
    }

    public function testCustomQueueResolverIsUsed(): void
    {
        $resolver = new class implements JobQueueResolverInterface {
            public function resolveQueue(WorkflowState $state, Job $job): ?string
            {
                return 'bulk';
            }
        };
        [$orchestrator, , , $runner, $jobStateManager, $trigger] = $this->createOrchestrator(['queues.yaml'], null, asynchronous: true, queueResolver: $resolver);
        $handler = new JobConsumerHandler($runner, $orchestrator, $jobStateManager);

        $orchestrator->startWorkflow('Queues');

        $this->assertSame(['download' => 'bulk', 'notify' => 'bulk'], $this->consumeQueues($trigger, $handler));
    }

    public function testRerunJobIsTriggeredOnItsQueue(): void
    {
        [$orchestrator, $stateRepository, , $runner, $jobStateManager, $trigger] = $this->createOrchestrator(['queues.yaml'], null, asynchronous: true);
        $handler = new JobConsumerHandler($runner, $orchestrator, $jobStateManager);

        $workflowState = $orchestrator->startWorkflow('Queues');
        $this->consumeQueues($trigger, $handler);
        $this->assertSame(WorkflowState::STATUS_SUCCESS, $stateRepository->getWorkflowState($workflowState->getId())->getStatus());

        $orchestrator->rerunJobs($workflowState->getId(), 'download');

        $this->assertSame(['download' => 'heavy'], $this->consumeQueues($trigger, $handler));
    }

    public function testRepositoryReceivesTheEventOfTheRun(): void
    {
        $repository = null;
        [$orchestrator, $stateRepository, , $runner, $jobStateManager, $trigger] = $this->createOrchestrator(
            ['event-run.yaml'],
            null,
            asynchronous: true,
            workflowRepositoryDecorator: static function (WorkflowRepositoryInterface $decorated) use (&$repository): WorkflowRepositoryInterface {
                return $repository = new EventRecordingWorkflowRepository($decorated);
            },
        );
        $handler = new JobConsumerHandler($runner, $orchestrator, $jobStateManager);

        $workflowState = $orchestrator->startWorkflow('Event run', new WorkflowEvent('run', ['foo' => 'bar']));
        $this->consumeQueues($trigger, $handler);
        $this->assertSame(WorkflowState::STATUS_SUCCESS, $stateRepository->getWorkflowState($workflowState->getId())->getStatus());

        $orchestrator->rerunJobs($workflowState->getId(), 'second');
        $this->consumeQueues($trigger, $handler);

        $this->assertJobResultsStates([
            'first' => JobState::STATUS_SUCCESS,
            'second' => JobState::STATUS_SUCCESS,
        ], $stateRepository, $workflowState->getId());

        // The start, the execution and the continuation after each job, the rerun
        $this->assertGreaterThanOrEqual(6, count($repository->loads));
        foreach ($repository->loads as [$name, $event]) {
            $this->assertSame('Event run', $name);
            $this->assertInstanceOf(WorkflowEvent::class, $event);
            $this->assertSame('run', $event->getName());
            $this->assertSame(['foo' => 'bar'], $event->getInputs()->getArrayCopy());
        }
    }

    public function testRetryableFailuresAreRetriedInBulk(): void
    {
        [$orchestrator, $stateRepository] = $this->createOrchestrator(['retry.yaml'], null, actions: [
            FlakyAction::class => new FlakyAction([new TransientError('Storage unavailable')]),
        ]);

        // Run synchronously, the transient failure cannot be attempted again
        $workflowId = $orchestrator->startWorkflow('Retry')->getId();
        $failed = $stateRepository->getLastJobState($workflowId, 'flaky');
        $this->assertSame(JobState::STATUS_FAILURE, $failed->getStatus());
        $this->assertTrue($failed->isRetryable());
        $this->assertSame(WorkflowState::STATUS_FAILURE, $stateRepository->getWorkflowState($workflowId)->getStatus());

        $this->assertSame(1, $orchestrator->retryRetryableJobs($workflowId));

        $retried = $stateRepository->getLastJobState($workflowId, 'flaky');
        $this->assertNotSame($failed->getId(), $retried->getId());
        $this->assertSame(JobState::STATUS_SUCCESS, $retried->getStatus());
        $this->assertSame(1, $retried->getAttempt());
        $this->assertSame(0, $orchestrator->retryRetryableJobs($workflowId));
    }

    public function testFinalFailuresAreNotRetriedInBulk(): void
    {
        [$orchestrator, $stateRepository] = $this->createOrchestrator(['retry.yaml'], null, actions: [
            FlakyAction::class => new FlakyAction([new \LogicException('Unsupported file')]),
        ]);

        $workflowId = $orchestrator->startWorkflow('Retry')->getId();
        $this->assertFalse($stateRepository->getLastJobState($workflowId, 'flaky')->isRetryable());

        $this->assertSame(0, $orchestrator->retryRetryableJobs($workflowId));
        $this->assertCount(1, $stateRepository->getJobStates($workflowId, 'flaky'));
    }

    /**
     * @return array<string, string|null> the queue of each triggered job, by job ID
     */
    private function consumeQueues(QueuedJobTrigger $trigger, JobConsumerHandler $handler): array
    {
        $queues = [];
        while (null !== $jobTrigger = $trigger->shift()) {
            $queues[$jobTrigger->getJobId()] = $jobTrigger->getQueue();
            $handler(new JobConsumer($jobTrigger->getWorkflowId(), $jobTrigger->getJobId(), $jobTrigger->getJobStateId()), 0);
        }

        return $queues;
    }
}
