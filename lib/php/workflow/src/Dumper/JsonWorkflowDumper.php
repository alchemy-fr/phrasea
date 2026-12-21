<?php

declare(strict_types=1);

namespace Alchemy\Workflow\Dumper;

use Alchemy\Workflow\Planner\Plan;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\StateUtil;
use Alchemy\Workflow\State\WorkflowState;
use Symfony\Component\Console\Output\OutputInterface;

class JsonWorkflowDumper implements WorkflowDumperInterface
{
    public function dumpWorkflow(WorkflowState $state, Plan $plan, OutputInterface $output): void
    {
        $stages = [];
        $plannedJobIds = [];
        foreach ($plan->getStages() as $stageIndex => $stage) {
            $jobs = [];

            foreach ($stage->getRuns() as $run) {
                $j = $run->getJob();
                $jobId = $j->getId();
                $plannedJobIds[$jobId] = true;

                $jobs[] = self::filterNulls([
                    'jobId' => $jobId,
                    'name' => $j->getName(),
                    'needs' => array_values($j->getNeeds()->getArrayCopy()),
                    'if' => $j->getIf(),
                    'with' => $j->getWith(),
                    'disabled' => $j->isDisabled(),
                    'disabledReason' => $j->getDisabledReason(),
                    ...self::dumpJobState($state->getLastJobState($jobId)),
                ]);
            }

            $stages[] = [
                'stage' => $stageIndex + 1,
                'jobs' => $jobs,
            ];
        }

        // Jobs run before the definition of the workflow changed: they cannot be run any more
        $missingJobs = [];
        foreach ($state->getJobIds() as $jobId) {
            if (isset($plannedJobIds[$jobId])) {
                continue;
            }

            $missingJobs[] = self::filterNulls([
                'jobId' => $jobId,
                'name' => $jobId,
                'missing' => true,
                ...self::dumpJobState($state->getLastJobState($jobId)),
            ]);
        }

        $out = [
            'id' => $state->getId(),
            'name' => $state->getWorkflowName(),
            'status' => $state->getStatus(),
            'startedAt' => $state->getStartedAt()->formatAtom(),
            'endedAt' => $state->getEndedAt()?->formatAtom(),
            'stages' => $stages,
            'duration' => StateUtil::getFormattedDuration($state->getDuration()),
            'context' => $state->getContext(),
        ];

        if (!empty($missingJobs)) {
            $out['missingJobs'] = $missingJobs;
        }

        if (null !== $event = $state->getEvent()) {
            $out['event'] = [
                'name' => $event->getName(),
                'inputs' => $event->getInputs(),
            ];
        }

        $output->write(json_encode($out, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array<string, mixed>
     */
    private static function dumpJobState(?JobState $jobState): array
    {
        if (null === $jobState) {
            return [];
        }

        $job = [
            'stateId' => $jobState->getId(),
            'status' => $jobState->getStatus(),
            'number' => $jobState->getNumber(),
            'attempt' => $jobState->getAttempt(),
            'retryable' => $jobState->isRetryable(),
            'inputs' => $jobState->getInputs(),
            'outputs' => $jobState->getOutputs(),
            'triggeredAt' => $jobState->getTriggeredAt()->formatAtom(),
            'startedAt' => $jobState->getStartedAt()?->formatAtom(),
            'endedAt' => $jobState->getEndedAt()?->formatAtom(),
            'duration' => StateUtil::getFormattedDuration($jobState->getDuration()),
            'skipReason' => $jobState->getSkipReason(),
        ];

        if (!empty($jobState->getErrors())) {
            $job['errors'] = $jobState->getErrors();
        }

        return $job;
    }

    /**
     * @param array<string, mixed> $job
     *
     * @return array<string, mixed>
     */
    private static function filterNulls(array $job): array
    {
        return array_filter($job, static fn ($v): bool => null !== $v);
    }
}
