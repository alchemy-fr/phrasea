<?php

declare(strict_types=1);

namespace Alchemy\Workflow\Tests\Dumper;

use Alchemy\Workflow\Date\MicroDateTime;
use Alchemy\Workflow\Dumper\JsonWorkflowDumper;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\Repository\StateRepositoryInterface;
use Alchemy\Workflow\State\WorkflowState;
use Symfony\Component\Console\Output\BufferedOutput;

class JsonDumperTest extends AbstractDumperTestCase
{
    public function testJsonDumper(): void
    {
        $workflowState = $this->createWorkflowState('42');

        $planner = $this->createPlanner([
            'echoer.yaml',
        ]);
        $plan = $planner->planAll();

        $output = new BufferedOutput();
        (new JsonWorkflowDumper())->dumpWorkflow($workflowState, $plan, $output);

        $out = json_decode($output->fetch(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertEquals([
            'id' => '42',
            'name' => 'foo',
            'status' => WorkflowState::STATUS_STARTED,
            'startedAt' => $out['startedAt'],
            'endedAt' => null,
            'stages' => [
                [
                    'stage' => 1,
                    'jobs' => [
                        [
                            'jobId' => 'intro',
                            'name' => 'intro',
                            'status' => JobState::STATUS_SUCCESS,
                            'startedAt' => '2000-05-12T12:12:42.424242+00:00',
                            'endedAt' => '2000-05-12T12:12:43.424242+00:00',
                            'triggeredAt' => $out['stages'][0]['jobs'][0]['triggeredAt'],
                            'outputs' => [],
                            'duration' => '1.000s',
                            'needs' => [],
                            'with' => [],
                            'disabled' => false,
                            'stateId' => 'intro-0',
                            'number' => 0,
                            'attempt' => 1,
                        ],
                        [
                            'jobId' => 'never-called',
                            'name' => 'never-called',
                            'status' => JobState::STATUS_SKIPPED,
                            'outputs' => [],
                            'duration' => '-',
                            'needs' => [],
                            'triggeredAt' => $out['stages'][0]['jobs'][1]['triggeredAt'],
                            'if' => 'env.WF_TEST == "bar"',
                            'with' => [],
                            'disabled' => false,
                            'stateId' => 'never-called-0',
                            'number' => 0,
                            'attempt' => 1,
                            'skipReason' => 'Condition not met: env.WF_TEST == "bar"',
                        ],
                    ],
                ],
                [
                    'stage' => 2,
                    'jobs' => [
                        [
                            'jobId' => 'content',
                            'name' => 'content',
                            'status' => JobState::STATUS_RUNNING,
                            'startedAt' => '2000-05-12T12:12:44.424242+00:00',
                            'triggeredAt' => $out['stages'][1]['jobs'][0]['triggeredAt'],
                            'outputs' => [],
                            'duration' => '-',
                            'needs' => [
                                'intro',
                            ],
                            'inputs' => [
                                'foo' => 'bar',
                                'baz' => 42,
                            ],
                            'with' => [],
                            'disabled' => false,
                            'stateId' => 'content-0',
                            'number' => 0,
                            'attempt' => 1,
                        ],
                        [
                            'jobId' => 'content_bis',
                            'name' => 'content_bis',
                            'status' => JobState::STATUS_RUNNING,
                            'startedAt' => '2000-05-12T12:12:44.424242+00:00',
                            'triggeredAt' => $out['stages'][1]['jobs'][1]['triggeredAt'],
                            'outputs' => [],
                            'duration' => '-',
                            'needs' => [
                                'intro',
                            ],
                            'inputs' => [],
                            'with' => [
                                'foo' => 'bar',
                            ],
                            'disabled' => false,
                            'stateId' => 'content_bis-0',
                            'number' => 0,
                            'attempt' => 1,
                        ],
                    ],
                ],
                [
                    'stage' => 3,
                    'jobs' => [
                        [
                            'jobId' => 'outro',
                            'name' => 'outro',
                            'needs' => [
                                'content',
                                'content_bis',
                            ],
                            'with' => [],
                            'disabled' => false,
                        ],
                    ],
                ],
            ],
            'duration' => '-',
            'context' => [],
        ], $out);
    }

    public function testJobsMissingFromTheDefinitionAreDumpedApart(): void
    {
        $workflowId = '42';
        $intro = new JobState($workflowId, 'intro', JobState::STATUS_SUCCESS, id: 'intro-0');
        $removed = new JobState($workflowId, 'removed', JobState::STATUS_RUNNING, id: 'removed-0');
        $removed->setStartedAt(new MicroDateTime('2000-05-12T12:12:44', 424242));

        $stateRepository = $this->createStub(StateRepositoryInterface::class);
        $stateRepository->method('getJobIds')->willReturn(['intro', 'removed']);
        $stateRepository->method('getLastJobState')->willReturnCallback(static fn (string $wid, string $jobId): ?JobState => match ($jobId) {
            'intro' => $intro,
            'removed' => $removed,
            default => null,
        });
        $workflowState = new WorkflowState($stateRepository, 'foo', null, $workflowId);

        $output = new BufferedOutput();
        (new JsonWorkflowDumper())->dumpWorkflow($workflowState, $this->createPlanner(['echoer.yaml'])->planAll(), $output);
        $out = json_decode($output->fetch(), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('intro', $out['stages'][0]['jobs'][0]['jobId']);
        $this->assertArrayNotHasKey('missing', $out['stages'][0]['jobs'][0]);
        $this->assertEquals([
            [
                'jobId' => 'removed',
                'name' => 'removed',
                'missing' => true,
                'stateId' => 'removed-0',
                'status' => JobState::STATUS_RUNNING,
                'number' => 0,
                'attempt' => 1,
                'outputs' => [],
                'triggeredAt' => $out['missingJobs'][0]['triggeredAt'],
                'startedAt' => '2000-05-12T12:12:44.424242+00:00',
                'duration' => '-',
            ],
        ], $out['missingJobs']);
    }

    public function testAttemptAndRetryableAreDumped(): void
    {
        $workflowId = '42';
        $intro = new JobState($workflowId, 'intro', JobState::STATUS_FAILURE, id: 'intro-1', number: 1);
        $intro->setAttempt(2);
        $intro->setRetryable(true);
        $neverCalled = new JobState($workflowId, 'never-called', JobState::STATUS_SKIPPED, id: 'never-called-0');

        $stateRepository = $this->createStub(StateRepositoryInterface::class);
        $stateRepository->method('getJobIds')->willReturn(['intro', 'never-called']);
        $stateRepository->method('getLastJobState')->willReturnCallback(static fn (string $wid, string $jobId): ?JobState => match ($jobId) {
            'intro' => $intro,
            'never-called' => $neverCalled,
            default => null,
        });
        $workflowState = new WorkflowState($stateRepository, 'foo', null, $workflowId);

        $output = new BufferedOutput();
        (new JsonWorkflowDumper())->dumpWorkflow($workflowState, $this->createPlanner(['echoer.yaml'])->planAll(), $output);
        $jobs = json_decode($output->fetch(), true, 512, JSON_THROW_ON_ERROR)['stages'][0]['jobs'];

        $this->assertSame('intro', $jobs[0]['jobId']);
        $this->assertSame(2, $jobs[0]['attempt']);
        $this->assertTrue($jobs[0]['retryable']);
        $this->assertSame('never-called', $jobs[1]['jobId']);
        $this->assertSame(1, $jobs[1]['attempt']);
        $this->assertArrayNotHasKey('retryable', $jobs[1]);
    }

    public function testNoMissingJobsKeyWhenEveryJobIsPlanned(): void
    {
        $stateRepository = $this->createStub(StateRepositoryInterface::class);
        $stateRepository->method('getJobIds')->willReturn(['intro', 'outro']);
        $workflowState = new WorkflowState($stateRepository, 'foo', null, '42');

        $output = new BufferedOutput();
        (new JsonWorkflowDumper())->dumpWorkflow($workflowState, $this->createPlanner(['echoer.yaml'])->planAll(), $output);

        $this->assertArrayNotHasKey('missingJobs', json_decode($output->fetch(), true, 512, JSON_THROW_ON_ERROR));
    }
}
