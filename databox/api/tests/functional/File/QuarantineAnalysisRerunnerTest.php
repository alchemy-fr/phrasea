<?php

declare(strict_types=1);

namespace App\Tests\Functional\File;

use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\Repository\StateRepositoryInterface;
use Alchemy\Workflow\State\WorkflowState as ModelWorkflowState;
use Alchemy\WorkflowBundle\Doctrine\DoctrineStateRepository;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetStatusEnum;
use App\Entity\Core\File;
use App\Entity\Core\Workspace;
use App\Entity\Integration\WorkspaceIntegration;
use App\Entity\Workflow\WorkflowState;
use App\Integration\Core\ContentCheck\ContentCheckIntegration;
use App\Integration\Core\FileAnalyzer\FileAnalyzerIntegration;
use App\Integration\IntegrationManager;
use App\Integration\WorkflowHelper;
use App\Service\Asset\QuarantineAnalysisRerunner;
use App\Service\Asset\QuarantineAnalysisRerunResult;
use App\Service\Asset\QuarantineResolver;
use App\Service\Workflow\Event\AssetIngestWorkflowEvent;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\InterceptedTransports;

/**
 * The rerun of the content check or the analysis of a quarantined asset, in its latest ingest workflow.
 */
final class QuarantineAnalysisRerunnerTest extends AbstractDataboxTestCase
{
    private InterceptedTransports $jobQueues;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        // Keep the triggered jobs queued instead of running them
        $this->jobQueues = InterceptedTransports::intercept(self::getContainer(), 'p2', 'heavy', 'heavy_low');
    }

    protected function tearDown(): void
    {
        $this->jobQueues->reset();
        parent::tearDown();
    }

    public function testARefusedContentIsCheckedAgain(): void
    {
        $workspace = $this->getOrCreateDefaultWorkspace();
        $checkJobId = $this->getJobId($this->findContentCheck($workspace));
        $analyzerJobId = $this->getJobId($this->createAnalyzerIntegration($workspace, $this->findContentCheck($workspace)));
        $asset = $this->createQuarantinedAsset($workspace, rejected: true);
        $workflow = $this->createIngestWorkflow($asset);
        $this->createJobState($workflow, $checkJobId, JobState::STATUS_FAILURE);

        $result = $this->rerun($asset);

        $this->assertNull($result->reason);
        $this->assertSame([$checkJobId], $result->jobIds);
        $this->assertCount(2, $this->getStateRepository()->getJobStates($workflow->getId(), $checkJobId));
        $this->assertTrue($this->getTriggeredState($workflow, $checkJobId)->getInputs()['rerun'] ?? null);
        $this->assertSame([], $this->getStateRepository()->getJobStates($workflow->getId(), $analyzerJobId), 'the analysis waits for the check');
        $this->assertTrue($this->reloadSource($asset)->isContentRejected(), 'the check decides');
    }

    public function testAnAcceptedContentIsAnalyzedAgain(): void
    {
        $workspace = $this->getOrCreateDefaultWorkspace();
        $checkJobId = $this->getJobId($this->findContentCheck($workspace));
        $analyzerJobId = $this->getJobId($this->createAnalyzerIntegration($workspace, $this->findContentCheck($workspace)));
        $asset = $this->createQuarantinedAsset($workspace, rejected: false);
        $workflow = $this->createIngestWorkflow($asset);
        $this->createJobState($workflow, $checkJobId, JobState::STATUS_SUCCESS);
        $this->createJobState($workflow, $analyzerJobId, JobState::STATUS_FAILURE);

        $result = $this->rerun($asset);

        $this->assertSame([$analyzerJobId], $result->jobIds);
        $this->assertCount(2, $this->getStateRepository()->getJobStates($workflow->getId(), $analyzerJobId));
        $this->assertTrue($this->getTriggeredState($workflow, $analyzerJobId)->getInputs()['rerun'] ?? null, 'the analysis is forced');
        $this->assertCount(1, $this->getStateRepository()->getJobStates($workflow->getId(), $checkJobId));
        $this->assertSame(AssetStatusEnum::Quarantined, $this->reloadAsset($asset)->getStatus());
    }

    public function testNothingIsRerunWhileTheCheckRuns(): void
    {
        $workspace = $this->getOrCreateDefaultWorkspace();
        $checkJobId = $this->getJobId($this->findContentCheck($workspace));
        $asset = $this->createQuarantinedAsset($workspace, rejected: true);
        $workflow = $this->createIngestWorkflow($asset, ModelWorkflowState::STATUS_STARTED);
        $this->createJobState($workflow, $checkJobId, JobState::STATUS_RUNNING);

        $result = $this->rerun($asset);

        $this->assertSame(QuarantineAnalysisRerunner::REASON_ANALYSIS_IN_PROGRESS, $result->reason);
        $this->assertCount(1, $this->getStateRepository()->getJobStates($workflow->getId(), $checkJobId));
        $this->assertSame([], $this->jobQueues->getSent());
    }

    public function testARefusalNoCheckReviewsAnyMoreIsLifted(): void
    {
        $workspace = $this->getOrCreateDefaultWorkspace();
        $contentCheck = $this->findContentCheck($workspace);
        $checkJobId = $this->getJobId($contentCheck);
        $contentCheck->setEnabled(false);
        $analyzerJobId = $this->getJobId($this->createAnalyzerIntegration($workspace));
        $asset = $this->createQuarantinedAsset($workspace, rejected: true);
        $workflow = $this->createIngestWorkflow($asset);
        $this->createJobState($workflow, $checkJobId, JobState::STATUS_FAILURE);
        $this->createJobState($workflow, $analyzerJobId, JobState::STATUS_FAILURE);

        $result = $this->rerun($asset);

        $this->assertSame([$analyzerJobId], $result->jobIds, 'the analysis decides');
        $this->assertFalse($this->reloadSource($asset)->isContentRejected());
        $this->assertSame(AssetStatusEnum::Quarantined, $this->reloadAsset($asset)->getStatus());
        $this->assertCount(1, $this->getStateRepository()->getJobStates($workflow->getId(), $checkJobId));
    }

    public function testOnlyABypassCanLiftARefusalNoCheckReviews(): void
    {
        $workspace = $this->getOrCreateDefaultWorkspace();
        $contentCheck = $this->findContentCheck($workspace);
        $checkJobId = $this->getJobId($contentCheck);
        $contentCheck->setEnabled(false);
        $asset = $this->createQuarantinedAsset($workspace, rejected: true);
        $workflow = $this->createIngestWorkflow($asset);
        $this->createJobState($workflow, $checkJobId, JobState::STATUS_FAILURE);

        $result = $this->rerun($asset, canLiftRefusal: false);

        $this->assertSame(QuarantineResolver::REASON_FORBIDDEN, $result->reason);
        $this->assertTrue($this->reloadSource($asset)->isContentRejected());
        $this->assertSame(AssetStatusEnum::Quarantined, $this->reloadAsset($asset)->getStatus());
        $this->assertSame([], $this->jobQueues->getSent());
    }

    public function testWithoutCheckNorAnalysisTheAssetLeavesTheQuarantine(): void
    {
        $workspace = $this->getOrCreateDefaultWorkspace();
        $contentCheck = $this->findContentCheck($workspace);
        $checkJobId = $this->getJobId($contentCheck);
        $contentCheck->setEnabled(false);
        $asset = $this->createQuarantinedAsset($workspace, rejected: true);
        $workflow = $this->createIngestWorkflow($asset);
        $this->createJobState($workflow, $checkJobId, JobState::STATUS_FAILURE);

        $result = $this->rerun($asset);

        $this->assertTrue($result->ingestDispatched, 'the integrations which waited for the check run');
        $this->assertFalse($this->reloadSource($asset)->isContentRejected());
        $this->assertSame(AssetStatusEnum::Accepted, $this->reloadAsset($asset)->getStatus());
        $this->assertCount(2, self::getEntityManager()->getRepository(WorkflowState::class)->findBy(['asset' => $asset->getId()]));
    }

    public function testACheckAddedSinceTheLatestRunStartsANewIngest(): void
    {
        $workspace = $this->getOrCreateDefaultWorkspace();
        $asset = $this->createQuarantinedAsset($workspace, rejected: true);
        // The latest run has no state for the check
        $this->createIngestWorkflow($asset);

        $result = $this->rerun($asset);

        $this->assertTrue($result->ingestDispatched);
        $this->assertTrue($this->reloadSource($asset)->isContentRejected());
        $this->assertCount(2, self::getEntityManager()->getRepository(WorkflowState::class)->findBy(['asset' => $asset->getId()]));
    }

    private function rerun(Asset $asset, bool $canLiftRefusal = true): QuarantineAnalysisRerunResult
    {
        $em = self::getEntityManager();
        $em->flush();
        $em->clear();
        // Only what the rerun sends
        $this->jobQueues->reset();

        $result = self::getService(QuarantineAnalysisRerunner::class)->rerun($em->find(Asset::class, $asset->getId()), $canLiftRefusal);

        // Drop the cached states so that the assertions read the database
        $this->getStateRepository()->flush();

        return $result;
    }

    /**
     * The state of the job triggered by the rerun (the states created by the test have the same date).
     */
    private function getTriggeredState(ModelWorkflowState $workflow, string $jobId): JobState
    {
        $triggered = array_values(array_filter(
            $this->getStateRepository()->getJobStates($workflow->getId(), $jobId),
            static fn (JobState $state): bool => JobState::STATUS_TRIGGERED === $state->getStatus(),
        ));
        $this->assertCount(1, $triggered);

        return $triggered[0];
    }

    private function findContentCheck(Workspace $workspace): WorkspaceIntegration
    {
        $integration = self::getEntityManager()->getRepository(WorkspaceIntegration::class)->findOneBy([
            'workspace' => $workspace->getId(),
            'integration' => ContentCheckIntegration::NAME,
        ]);
        $this->assertNotNull($integration, 'every workspace is created with a content check');

        return $integration;
    }

    private function createAnalyzerIntegration(Workspace $workspace, ?WorkspaceIntegration $need = null): WorkspaceIntegration
    {
        $integration = new WorkspaceIntegration();
        if (null !== $need) {
            $integration->getNeeds()->add($need);
        }
        $integration->setWorkspace($workspace);
        $integration->setOwnerId($workspace->getOwnerId());
        $integration->setPublic(false);
        $integration->setIntegration(FileAnalyzerIntegration::getName());
        $integration->setConfig(['analyzers' => []]);
        self::getEntityManager()->persist($integration);
        self::getEntityManager()->flush();

        return $integration;
    }

    private function getJobId(WorkspaceIntegration $integration): string
    {
        return WorkflowHelper::getJobIdPrefix(self::getService(IntegrationManager::class)->getIntegrationConfiguration($integration));
    }

    private function createQuarantinedAsset(Workspace $workspace, bool $rejected): Asset
    {
        $em = self::getEntityManager();

        $file = new File();
        $file->setWorkspace($workspace);
        $file->setStorage(File::STORAGE_S3_MAIN);
        $file->setPath('test/'.uniqid().'.jpg');
        $file->setType('image/jpeg');
        $file->setDetectedType('image/png');
        if ($rejected) {
            $file->rejectContent('File type "image/png" with extension "jpg" is not allowed');
        } else {
            $file->setAnalysisResult(File::ANALYSIS_FAILED, message: 'Duplicate');
        }
        $em->persist($file);

        $asset = $this->createAsset(['workspace' => $workspace, 'no_flush' => true]);
        $asset->setSource($file);
        $asset->setStatus(AssetStatusEnum::Quarantined);
        $em->flush();

        return $asset;
    }

    private function createIngestWorkflow(Asset $asset, int $status = ModelWorkflowState::STATUS_FAILURE): ModelWorkflowState
    {
        $stateRepository = $this->getStateRepository();

        $state = new ModelWorkflowState(
            $stateRepository,
            AssetIngestWorkflowEvent::getWorkflowName($asset->getWorkspaceId()),
            AssetIngestWorkflowEvent::createEvent($asset),
        );
        $state->setStatus($status);
        $stateRepository->persistWorkflowState($state);

        return $state;
    }

    private function createJobState(ModelWorkflowState $workflow, string $jobId, int $status): void
    {
        $stateRepository = $this->getStateRepository();

        $jobState = $stateRepository->createJobState($workflow->getId(), $jobId);
        $jobState->setStatus($status);
        $stateRepository->persistJobState($jobState);
    }

    private function reloadAsset(Asset $asset): Asset
    {
        $em = self::getEntityManager();
        $em->clear();

        return $em->find(Asset::class, $asset->getId());
    }

    private function reloadSource(Asset $asset): File
    {
        return $this->reloadAsset($asset)->getSource();
    }

    private function getStateRepository(): DoctrineStateRepository
    {
        /** @var DoctrineStateRepository $stateRepository */
        $stateRepository = self::getService(StateRepositoryInterface::class);

        return $stateRepository;
    }
}
