<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Workflow;

use Alchemy\Workflow\Event\WorkflowEvent;
use Alchemy\Workflow\Model\Job;
use Alchemy\Workflow\Model\OnEvent;
use Alchemy\Workflow\Model\Workflow;
use Alchemy\Workflow\Repository\WorkflowRepositoryInterface;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\Repository\StateRepositoryInterface;
use Alchemy\Workflow\State\WorkflowState as ModelWorkflowState;
use Alchemy\WorkflowBundle\Doctrine\DoctrineStateRepository;
use App\Api\Model\Output\WorkflowProgressOutput;
use App\Entity\Workflow\WorkflowState;
use App\Service\Workflow\WorkflowProgressResolver;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;

final class WorkflowProgressResolverTest extends TestCase
{
    private DoctrineStateRepository&MockObject $stateRepository;
    private WorkflowRepositoryInterface&MockObject $workflowRepository;
    private LoggerInterface&MockObject $logger;

    protected function setUp(): void
    {
        $this->stateRepository = $this->createMock(DoctrineStateRepository::class);
        $this->workflowRepository = $this->createMock(WorkflowRepositoryInterface::class);
        $this->logger = $this->createMock(LoggerInterface::class);
    }

    private function createResolver(): WorkflowProgressResolver
    {
        return new WorkflowProgressResolver($this->stateRepository, $this->workflowRepository, $this->logger);
    }

    private function createRun(string $name, int $status = ModelWorkflowState::STATUS_STARTED): WorkflowState
    {
        $state = new ModelWorkflowState($this->createStub(StateRepositoryInterface::class), $name, new WorkflowEvent('ev'));
        $state->setStatus($status);
        $entity = new WorkflowState($state->getId());
        $entity->setState($state, $this->createStub(EntityManagerInterface::class));

        return $entity;
    }

    /**
     * extract (Extract), then thumbnail (Thumbnail) and ocr (disabled), then publish.
     */
    private static function createDefinition(): Workflow
    {
        $workflow = new Workflow('wf');
        $workflow->getOn()->offsetSet('ev', new OnEvent('ev'));
        $jobs = $workflow->getJobs();

        $extract = new Job('extract');
        $extract->setName('Extract');
        $jobs->offsetSet('extract', $extract);

        $thumbnail = new Job('thumbnail');
        $thumbnail->setName('Thumbnail');
        $thumbnail->getNeeds()->append('extract');
        $jobs->offsetSet('thumbnail', $thumbnail);

        $ocr = new Job('ocr');
        $ocr->getNeeds()->append('extract');
        $ocr->markDisabled('Integration is disabled');
        $jobs->offsetSet('ocr', $ocr);

        $publish = new Job('publish');
        $publish->getNeeds()->append('thumbnail');
        $jobs->offsetSet('publish', $publish);

        return $workflow;
    }

    public function testTheDisabledJobsAreLeftOut(): void
    {
        $run = $this->createRun('wf');
        $this->workflowRepository->method('loadWorkflowByName')->willReturn(self::createDefinition());
        $this->stateRepository->method('getLastJobStatuses')->with([$run->getId()])->willReturn([
            $run->getId() => [
                'extract' => JobState::STATUS_SUCCESS,
                'thumbnail' => JobState::STATUS_RUNNING,
                'ocr' => JobState::STATUS_SKIPPED,
            ],
        ]);

        $progress = $this->createResolver()->resolve([$run]);

        $this->assertEquals([
            $run->getId() => new WorkflowProgressOutput(total: 3, done: 1, failed: 0, running: ['Thumbnail']),
        ], $progress);
    }

    public function testARerunJobCountsWithItsLastState(): void
    {
        $run = $this->createRun('wf');
        $this->workflowRepository->method('loadWorkflowByName')->willReturn(self::createDefinition());
        // extract failed, then was rerun: its last state is triggered
        $this->stateRepository->method('getLastJobStatuses')->willReturn([
            $run->getId() => ['extract' => JobState::STATUS_TRIGGERED],
        ]);

        $progress = $this->createResolver()->resolve([$run]);

        $this->assertEquals(new WorkflowProgressOutput(total: 3, done: 0, failed: 0, running: ['Extract']), $progress[$run->getId()]);
    }

    public function testARetryingJobIsRunning(): void
    {
        $run = $this->createRun('wf');
        $this->workflowRepository->method('loadWorkflowByName')->willReturn(self::createDefinition());
        // extract failed with a transient error: its message is to be redelivered
        $this->stateRepository->method('getLastJobStatuses')->willReturn([
            $run->getId() => ['extract' => JobState::STATUS_RETRYING],
        ]);

        $progress = $this->createResolver()->resolve([$run]);

        $this->assertEquals(new WorkflowProgressOutput(total: 3, done: 0, failed: 0, running: ['Extract']), $progress[$run->getId()]);
    }

    public function testFailedJobsAreDoneAndCounted(): void
    {
        $run = $this->createRun('wf');
        $this->workflowRepository->method('loadWorkflowByName')->willReturn(self::createDefinition());
        $this->stateRepository->method('getLastJobStatuses')->willReturn([
            $run->getId() => [
                'extract' => JobState::STATUS_SUCCESS,
                'thumbnail' => JobState::STATUS_ERROR,
                'publish' => JobState::STATUS_FAILURE,
            ],
        ]);

        $progress = $this->createResolver()->resolve([$run]);

        $this->assertEquals(new WorkflowProgressOutput(total: 3, done: 3, failed: 2, running: []), $progress[$run->getId()]);
    }

    public function testOnlyTheRunningWorkflowsGetAProgress(): void
    {
        $ended = $this->createRun('wf', ModelWorkflowState::STATUS_SUCCESS);
        $this->workflowRepository->expects($this->never())->method('loadWorkflowByName');
        $this->stateRepository->expects($this->never())->method('getLastJobStatuses');

        $this->assertSame([], $this->createResolver()->resolve([$ended]));
    }

    public function testADefinitionIsLoadedOnceForTheSameWorkflowAndEvent(): void
    {
        $runs = [$this->createRun('wf'), $this->createRun('wf')];
        $this->workflowRepository->expects($this->once())->method('loadWorkflowByName')->with('wf')->willReturn(self::createDefinition());
        $this->stateRepository->expects($this->once())->method('getLastJobStatuses')->willReturn([]);

        $progress = $this->createResolver()->resolve($runs);

        $this->assertCount(2, $progress);
        $this->assertSame(0, $progress[$runs[1]->getId()]->done);
    }

    public function testAMissingDefinitionGivesNoProgress(): void
    {
        $missing = $this->createRun('gone');
        $other = $this->createRun('wf');
        $this->workflowRepository->method('loadWorkflowByName')->willReturnCallback(
            static fn (string $name): ?Workflow => 'wf' === $name ? self::createDefinition() : null,
        );
        $this->stateRepository->method('getLastJobStatuses')->willReturn([]);
        $this->logger->expects($this->once())->method('warning');

        $progress = $this->createResolver()->resolve([$missing, $other]);

        $this->assertSame([$other->getId()], array_keys($progress));
    }

    public function testADefinitionInErrorGivesNoProgress(): void
    {
        $run = $this->createRun('wf');
        $this->workflowRepository->method('loadWorkflowByName')->willThrowException(new \RuntimeException('Broken integration'));
        $this->stateRepository->method('getLastJobStatuses')->willReturn([]);
        $this->logger->expects($this->once())->method('error');

        $this->assertSame([], $this->createResolver()->resolve([$run]));
    }
}
