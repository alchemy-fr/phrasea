<?php

declare(strict_types=1);

namespace App\Service\Asset;

use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\Repository\StateRepositoryInterface;
use Alchemy\Workflow\WorkflowOrchestrator;
use App\Entity\Core\Asset;
use App\File\IngestWorkflowLocator;
use App\Integration\Core\ContentCheck\ContentCheckIntegration;
use App\Integration\Core\FileAnalyzer\FileAnalyzerIntegration;
use Doctrine\ORM\EntityManagerInterface;

/**
 * Checks and analyzes again the source file of a quarantined asset, with the
 * smallest trigger that does it:
 *
 * - the content check jobs of its latest ingest workflow, when the content was
 *   refused or the check did not succeed: once they succeed, the integrations
 *   waiting for them (analyses, renditions…) run;
 * - otherwise its analyzer jobs, forced to analyze the file again;
 * - a new ingest when none of these jobs ran in the latest workflow.
 *
 * A refusal no enabled content check can review any more (integration removed
 * or disabled since) is lifted, the analysis deciding, only when the caller may
 * bypass the quarantine: otherwise nothing is rerun.
 *
 * The asset stays quarantined until a job accepts its file.
 */
final readonly class QuarantineAnalysisRerunner
{
    final public const string REASON_ANALYSIS_IN_PROGRESS = 'analysis_in_progress';

    public function __construct(
        private EntityManagerInterface $em,
        private IngestWorkflowLocator $ingestWorkflowLocator,
        private StateRepositoryInterface $stateRepository,
        private WorkflowOrchestrator $workflowOrchestrator,
    ) {
    }

    /**
     * @param bool $canLiftRefusal whether a refusal no content check can review may be lifted
     *                             (AssetVoter::QUARANTINE_BYPASS on the asset)
     */
    public function rerun(Asset $asset, bool $canLiftRefusal = false): QuarantineAnalysisRerunResult
    {
        $source = $asset->getSource();
        $rejected = $source?->isContentRejected() ?? false;
        $checkJobIds = $this->ingestWorkflowLocator->getIntegrationJobIds($asset, ContentCheckIntegration::getName());
        $analyzerJobIds = $this->ingestWorkflowLocator->getIntegrationJobIds($asset, FileAnalyzerIntegration::getName());

        if ($rejected && empty($checkJobIds)) {
            if (!$canLiftRefusal) {
                return new QuarantineAnalysisRerunResult(reason: QuarantineResolver::REASON_FORBIDDEN);
            }

            // No enabled content check could review the refusal any more
            $source->clearContentRejection();
            $this->em->persist($source);
            if (empty($analyzerJobIds)) {
                // Nor any analysis: nothing refuses the file now
                $asset->setStatus($asset->getWorkspace()->getAssetDefaultStatus());
                $this->em->persist($asset);
            }
            $this->em->flush();
            $rejected = false;
        }

        $workflow = $this->ingestWorkflowLocator->findLatestIngestWorkflow($asset);
        if (null === $workflow) {
            return $this->dispatchIngest($asset);
        }

        $workflowId = $workflow->getId();
        $checksToRerun = [];
        $checkRan = false;
        foreach ($checkJobIds as $jobId) {
            $jobState = $this->stateRepository->getLastJobState($workflowId, $jobId);
            if (null === $jobState) {
                continue;
            }
            $checkRan = true;

            if ($rejected || !in_array($jobState->getStatus(), [JobState::STATUS_SUCCESS, JobState::STATUS_SKIPPED], true)) {
                $checksToRerun[$jobId] = $jobState;
            }
        }

        if (!empty($checksToRerun)) {
            return $this->rerunJobs($workflowId, $checksToRerun);
        }

        if ($rejected && !$checkRan) {
            // Content check added since the latest run
            return $this->dispatchIngest($asset);
        }

        $analyzersToRerun = [];
        foreach ($analyzerJobIds as $jobId) {
            $jobState = $this->stateRepository->getLastJobState($workflowId, $jobId);
            if (null !== $jobState) {
                $analyzersToRerun[$jobId] = $jobState;
            }
        }

        if (empty($analyzersToRerun)) {
            return $this->dispatchIngest($asset);
        }

        return $this->rerunJobs($workflowId, $analyzersToRerun);
    }

    /**
     * @param array<string, JobState> $jobStates the last state of each job to rerun, by job ID
     */
    private function rerunJobs(string $workflowId, array $jobStates): QuarantineAnalysisRerunResult
    {
        foreach ($jobStates as $jobState) {
            if (in_array($jobState->getStatus(), [JobState::STATUS_TRIGGERED, JobState::STATUS_RUNNING, JobState::STATUS_RETRYING], true)) {
                return new QuarantineAnalysisRerunResult(reason: self::REASON_ANALYSIS_IN_PROGRESS, workflowId: $workflowId);
            }
        }

        foreach (array_keys($jobStates) as $jobId) {
            $this->workflowOrchestrator->rerunJobs($workflowId, $jobId);
        }

        return new QuarantineAnalysisRerunResult(workflowId: $workflowId, jobIds: array_keys($jobStates));
    }

    private function dispatchIngest(Asset $asset): QuarantineAnalysisRerunResult
    {
        $this->ingestWorkflowLocator->dispatchIngest($asset);

        return new QuarantineAnalysisRerunResult(ingestDispatched: true);
    }
}
