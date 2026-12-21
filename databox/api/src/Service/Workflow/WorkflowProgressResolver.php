<?php

declare(strict_types=1);

namespace App\Service\Workflow;

use Alchemy\Workflow\Event\WorkflowEvent;
use Alchemy\Workflow\Planner\Plan;
use Alchemy\Workflow\Planner\WorkflowPlanner;
use Alchemy\Workflow\Repository\WorkflowRepositoryInterface;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\WorkflowState as ModelWorkflowState;
use Alchemy\WorkflowBundle\Doctrine\DoctrineStateRepository;
use App\Api\Model\Output\WorkflowProgressOutput;
use App\Entity\Workflow\WorkflowState;
use App\Service\Workflow\Event\AssetIngestWorkflowEvent;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Progress of the running workflows of a page over their jobs, with the rules of
 * computeWorkflowProgress() of the client, without loading the state of each job.
 */
final readonly class WorkflowProgressResolver
{
    private const array DONE_STATUSES = [
        JobState::STATUS_SUCCESS,
        JobState::STATUS_FAILURE,
        JobState::STATUS_SKIPPED,
        JobState::STATUS_ERROR,
        JobState::STATUS_CANCELLED,
    ];
    private const array RUNNING_STATUSES = [
        JobState::STATUS_TRIGGERED,
        JobState::STATUS_RUNNING,
        JobState::STATUS_RETRYING,
    ];
    private const array FAILED_STATUSES = [
        JobState::STATUS_FAILURE,
        JobState::STATUS_ERROR,
    ];

    public function __construct(
        #[Autowire(service: 'alchemy.workflow.state_repository')]
        private DoctrineStateRepository $stateRepository,
        private WorkflowRepositoryInterface $workflowRepository,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Only the running workflows get a progress. A workflow whose definition cannot be
     * loaded gets none: the error is logged, never thrown.
     *
     * @param iterable<WorkflowState> $workflows
     *
     * @return array<string, WorkflowProgressOutput> by workflow ID
     */
    public function resolve(iterable $workflows): array
    {
        $events = [];
        $running = [];
        foreach ($workflows as $workflow) {
            if (ModelWorkflowState::STATUS_STARTED !== $workflow->getStatus()) {
                continue;
            }

            try {
                $events[$workflow->getId()] = $workflow->getWorkflowState()->getEvent();
            } catch (\Throwable $e) {
                $this->logFailure($workflow, $e);
                continue;
            }
            $running[$workflow->getId()] = $workflow;
        }
        if (empty($running)) {
            return [];
        }

        $jobStatuses = $this->stateRepository->getLastJobStatuses(array_keys($running));

        /** @var array<string, Plan|null> $plans */
        $plans = [];
        $progress = [];
        foreach ($running as $id => $workflow) {
            $event = $events[$id];
            // What the definition depends on: the workflow name (workspace included) and the event
            $key = implode("\0", [
                $workflow->getName(),
                $event?->getName() ?? '',
                AssetIngestWorkflowEvent::hasImportSource($event) ? '1' : '0',
            ]);
            if (!array_key_exists($key, $plans)) {
                $plans[$key] = $this->loadPlan($workflow, $event);
            }

            if (null !== $plan = $plans[$key]) {
                $progress[$id] = self::computeProgress($plan, $jobStatuses[$id] ?? []);
            }
        }

        return $progress;
    }

    private function loadPlan(WorkflowState $workflow, ?WorkflowEvent $event): ?Plan
    {
        try {
            $definition = $this->workflowRepository->loadWorkflowByName($workflow->getName(), $event);
            if (null === $definition) {
                $this->logger->warning(sprintf('No progress for workflow "%s": no definition named "%s"', $workflow->getId(), $workflow->getName()));

                return null;
            }

            $planner = new WorkflowPlanner([$definition]);

            return null === $event ? $planner->planAll() : $planner->planEvent($event);
        } catch (\Throwable $e) {
            $this->logFailure($workflow, $e);

            return null;
        }
    }

    private function logFailure(WorkflowState $workflow, \Throwable $e): void
    {
        $this->logger->error(sprintf('No progress for workflow "%s": %s', $workflow->getId(), $e->getMessage()), [
            'exception' => $e,
        ]);
    }

    /**
     * @param array<string, int> $jobStatuses job ID => status of its last state
     */
    private static function computeProgress(Plan $plan, array $jobStatuses): WorkflowProgressOutput
    {
        $total = 0;
        $done = 0;
        $failed = 0;
        $running = [];
        foreach ($plan->getStages() as $stage) {
            foreach ($stage->getRuns() as $run) {
                $job = $run->getJob();
                if ($job->isDisabled()) {
                    continue;
                }
                ++$total;

                $status = $jobStatuses[$job->getId()] ?? null;
                if (null === $status) {
                    continue;
                }
                if (in_array($status, self::DONE_STATUSES, true)) {
                    ++$done;
                }
                if (in_array($status, self::RUNNING_STATUSES, true)) {
                    $running[] = $job->getName();
                }
                if (in_array($status, self::FAILED_STATUSES, true)) {
                    ++$failed;
                }
            }
        }

        return new WorkflowProgressOutput($total, $done, $failed, $running);
    }
}
