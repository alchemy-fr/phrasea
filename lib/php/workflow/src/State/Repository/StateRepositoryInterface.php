<?php

declare(strict_types=1);

namespace Alchemy\Workflow\State\Repository;

use Alchemy\Workflow\Exception\WorkflowStateNotFoundException;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\WorkflowState;

interface StateRepositoryInterface
{
    /**
     * @throws WorkflowStateNotFoundException if state does not exist
     */
    public function getWorkflowState(string $id): WorkflowState;

    public function persistWorkflowState(WorkflowState $state): void;

    public function getJobState(string $workflowId, string $jobStateId): ?JobState;

    public function getJobStates(string $workflowId, string $jobId): array;

    public function getLastJobState(string $workflowId, string $jobId): ?JobState;

    /**
     * IDs of the jobs having at least one state in the workflow run,
     * including the jobs no longer part of its definition.
     *
     * @return string[]
     */
    public function getJobIds(string $workflowId): array;

    public function persistJobState(JobState $state): void;

    public function removeJobState(string $workflowId, string $jobStateId): void;

    public function resetJobState(string $workflowId, string $jobId): void;

    public function createJobState(string $workflowId, string $jobId): JobState;
}
