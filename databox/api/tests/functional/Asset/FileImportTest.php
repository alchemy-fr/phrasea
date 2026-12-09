<?php

declare(strict_types=1);

namespace App\Tests\Functional\Asset;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\Workflow\Event\WorkflowEvent;
use Alchemy\Workflow\Executor\JobExecutionContext;
use Alchemy\Workflow\Executor\RunContext;
use Alchemy\Workflow\Message\JobConsumer;
use Alchemy\Workflow\Model\JobList;
use Alchemy\Workflow\Repository\WorkflowRepositoryInterface;
use Alchemy\Workflow\State\Inputs;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\Repository\StateRepositoryInterface;
use App\Consumer\Handler\File\ImportFile;
use App\Consumer\WorkerQueue;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\File;
use App\Entity\Core\Workspace;
use App\Entity\Integration\WorkspaceIntegration;
use App\Entity\Workflow\WorkflowState;
use App\Integration\Core\ContentCheck\ContentCheckIntegration;
use App\Integration\Core\FileAnalyzer\FileAnalyzerIntegration;
use App\Integration\Core\ReadMetadata\ReadMetadataIntegration;
use App\Service\Asset\Exception\RemoteFileNotFoundException;
use App\Service\Asset\FileImporter;
use App\Service\Asset\WorkspaceAssetIngester;
use App\Service\Workflow\Action\ImportSourceFileAction;
use App\Service\Workflow\Event\AssetIngestWorkflowEvent;
use App\Service\Workspace\WorkspaceDefaults;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Rendition\RenditionTestTrait;
use App\Tests\Functional\InterceptedTransports;

/**
 * Files created from a URL with "importFile": the source of an asset is imported
 * by the ingest workflow, a rendition file by an ImportFile message.
 */
final class FileImportTest extends AbstractDataboxTestCase
{
    use RenditionTestTrait;

    private const string EDITOR = KeycloakClientTestMock::USER_UID;
    private const string IMPORT_JOB_ID = ImportSourceFileAction::JOB_ID;

    private InterceptedTransports $queue;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        // Keep the workflow jobs (p2, heavy for the source import, heavy_low) and the ImportFile messages (heavy)
        // queued: running them would download the URLs.
        $this->queue = InterceptedTransports::intercept(self::getContainer(), 'p2', 'heavy', 'heavy_low');
    }

    public function testAssetSourceIsFlaggedAndLeftToTheIngestWorkflow(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);

        $response = $this->jsonRequest('POST', '/assets', self::EDITOR, [
            'workspace' => '/workspaces/'.$ws->getId(),
            'sourceFile' => self::importedSourceFile(),
        ]);
        $this->assertResponseStatusCodeSame(201);

        $asset = self::getEntityManager()->find(Asset::class, $response->toArray()['id']);
        $this->assertTrue($asset->getSource()->isImportPending());
        $this->assertSame([], $this->getImportedFileIds());

        // The ingest run includes the import job, triggered first
        $workflow = self::getEntityManager()->getRepository(WorkflowState::class)->findOneBy(['asset' => $asset->getId()]);
        $this->assertTrue($workflow->getEventInputs()[AssetIngestWorkflowEvent::IMPORT_SOURCE_INPUT]);
        $this->assertSame(JobState::STATUS_TRIGGERED, self::getService(StateRepositoryInterface::class)
            ->getLastJobState($workflow->getId(), self::IMPORT_JOB_ID)
            ->getStatus());
        $this->assertContains(self::IMPORT_JOB_ID, $this->getTriggeredJobIds());
        $this->assertNotContains(self::getContentCheckJobId($defaults), $this->getTriggeredJobIds());
    }

    public function testRenditionFileIsFlaggedAndImportedByMessage(): void
    {
        [$ws] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $asset = $this->createAsset(['workspace' => $ws, 'ownerId' => self::EDITOR]);

        $response = $this->jsonRequest('POST', '/renditions', self::EDITOR, [
            'assetId' => $asset->getId(),
            'name' => 'Preview',
            'sourceFile' => self::importedSourceFile(),
        ]);
        $this->assertResponseStatusCodeSame(201);

        $file = self::getEntityManager()->find(AssetRendition::class, $response->toArray()['id'])->getFile();
        $this->assertTrue($file->isImportPending());
        $this->assertSame([$file->getId()], $this->getImportedFileIds());
    }

    public function testNotFlaggedWithoutImportFile(): void
    {
        [$ws] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);

        $response = $this->jsonRequest('POST', '/assets', self::EDITOR, [
            'workspace' => '/workspaces/'.$ws->getId(),
            'sourceFile' => ['importFile' => false] + self::importedSourceFile(),
        ]);
        $this->assertResponseStatusCodeSame(201);

        $asset = self::getEntityManager()->find(Asset::class, $response->toArray()['id']);
        $this->assertFalse($asset->getSource()->isImportPending());
    }

    public function testIntegrationsWaitForTheSourceImport(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $integration = $this->createAnalyzerIntegration($ws, $defaults->integrations['contentCheck']);
        $contentCheckJobId = self::getContentCheckJobId($defaults);

        $jobs = $this->loadIngestJobs($ws, true);

        $importJob = $jobs->offsetGet(self::IMPORT_JOB_ID);
        $this->assertSame([], $importJob->getNeeds()->getArrayCopy());
        $this->assertSame(ImportSourceFileAction::class.'::evaluateIf', $importJob->getIf());
        $this->assertTrue($importJob->isContinueOnSkip());
        // The import is the only root: every other job runs after it, directly or not.
        foreach ($jobs as $jobId => $job) {
            if (self::IMPORT_JOB_ID !== $jobId) {
                $this->assertNotEmpty($job->getNeeds()->getArrayCopy(), $jobId);
            }
        }
        $this->assertSame([self::IMPORT_JOB_ID], $jobs->offsetGet($contentCheckJobId)->getNeeds()->getArrayCopy());
        // Through its need on the content check
        $this->assertSame([$contentCheckJobId], $jobs->offsetGet($this->getAnalyzerJobId($integration))->getNeeds()->getArrayCopy());

        // The download and the analysis run on their own worker queue, the content check on the default one
        $this->assertSame(WorkerQueue::HEAVY, $importJob->getQueue());
        $this->assertSame(WorkerQueue::HEAVY, $jobs->offsetGet($this->getAnalyzerJobId($integration))->getQueue());
        $this->assertNull($jobs->offsetGet($contentCheckJobId)->getQueue());
    }

    public function testNoImportJobWhenTheSourceIsNotToBeImported(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $integration = $this->createAnalyzerIntegration($ws, $defaults->integrations['contentCheck']);
        $contentCheckJobId = self::getContentCheckJobId($defaults);

        $jobs = $this->loadIngestJobs($ws, false);

        $this->assertFalse($jobs->offsetExists(self::IMPORT_JOB_ID));
        $this->assertSame([], $jobs->offsetGet($contentCheckJobId)->getNeeds()->getArrayCopy());
        // The content check is the only root
        foreach ($jobs as $jobId => $job) {
            if ($contentCheckJobId !== $jobId) {
                $this->assertNotEmpty($job->getNeeds()->getArrayCopy(), $jobId);
            }
        }
        $this->assertSame([$contentCheckJobId], $jobs->offsetGet($this->getAnalyzerJobId($integration))->getNeeds()->getArrayCopy());

        // A run with the import does not change the job shared with the other definitions
        $this->assertSame([self::IMPORT_JOB_ID], $this->loadIngestJobs($ws, true)->offsetGet($contentCheckJobId)->getNeeds()->getArrayCopy());
        $this->assertSame([], $this->loadIngestJobs($ws, false)->offsetGet($contentCheckJobId)->getNeeds()->getArrayCopy());
    }

    public function testRunsTriggeredWithoutTheImportInputHaveNoImportJob(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);

        $withoutEvent = self::getService(WorkflowRepositoryInterface::class)
            ->loadWorkflowByName(AssetIngestWorkflowEvent::getWorkflowName($ws->getId()))
            ->getJobs();

        foreach ([$this->loadIngestJobs($ws, null), $withoutEvent] as $jobs) {
            $this->assertFalse($jobs->offsetExists(self::IMPORT_JOB_ID));
            $this->assertSame([], $jobs->offsetGet(self::getContentCheckJobId($defaults))->getNeeds()->getArrayCopy());
        }
    }

    public function testIntegrationsRunWhenThereIsNothingToImport(): void
    {
        [$ws] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $integration = $this->createAnalyzerIntegration($ws);
        $asset = $this->createAsset(['workspace' => $ws, 'no_flush' => true]);
        $asset->setSource($this->createUrlFile($ws));
        self::getEntityManager()->flush();

        InterceptedTransports::stop(self::getContainer(), 'p2', 'heavy', 'heavy_low');
        self::getService(WorkspaceAssetIngester::class)->ingestAsset($asset, null);

        $workflow = self::getEntityManager()->getRepository(WorkflowState::class)->findOneBy(['asset' => $asset->getId()]);
        $this->assertFalse($workflow->getEventInputs()[AssetIngestWorkflowEvent::IMPORT_SOURCE_INPUT]);
        $stateRepository = self::getService(StateRepositoryInterface::class);
        $this->assertNull($stateRepository->getLastJobState($workflow->getId(), self::IMPORT_JOB_ID), 'no import job in the run');
        $this->assertNotNull($stateRepository->getLastJobState($workflow->getId(), $this->getAnalyzerJobId($integration)), 'the analyzer ran');
    }

    public function testJobsSkippedForAnAssetWithoutSourceGiveTheirReason(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $asset = $this->createAsset(['workspace' => $ws]);

        InterceptedTransports::stop(self::getContainer(), 'p2', 'heavy', 'heavy_low');
        self::getService(WorkspaceAssetIngester::class)->ingestAsset($asset, null);

        $workflow = self::getEntityManager()->getRepository(WorkflowState::class)->findOneBy(['asset' => $asset->getId()]);
        $readMetadataJobId = sprintf('%s:%s:extract', ReadMetadataIntegration::getName(), $defaults->integrations['readMetadata']->getId());
        $jobState = self::getService(StateRepositoryInterface::class)->getLastJobState($workflow->getId(), $readMetadataJobId);

        $this->assertSame(JobState::STATUS_SKIPPED, $jobState->getStatus());
        $this->assertSame('Asset has no source file', $jobState->getSkipReason());
    }

    public function testImportSourceFileActionRunsOnlyForAPendingSource(): void
    {
        [$ws] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $em = self::getEntityManager();

        $pending = $this->createUrlFile($ws);
        $pending->setImportPending(true);
        $pendingAsset = $this->createAsset(['workspace' => $ws, 'no_flush' => true]);
        $pendingAsset->setSource($pending);

        $notPendingAsset = $this->createAsset(['workspace' => $ws, 'no_flush' => true]);
        $notPendingAsset->setSource($this->createUrlFile($ws));

        $noSourceAsset = $this->createAsset(['workspace' => $ws]);
        $em->flush();

        $importer = $this->createMock(FileImporter::class);
        $importer->expects($this->once())
            ->method('importFile')
            ->with($this->callback(static fn (File $file): bool => $file->getId() === $pending->getId()));
        $action = new ImportSourceFileAction($importer, $em);

        $inputs = static fn (Asset $asset): Inputs => new Inputs(['assetId' => $asset->getId()]);
        $ifContext = function (Asset $asset) use ($inputs): JobExecutionContext {
            $context = $this->createMock(JobExecutionContext::class);
            $context->method('getInputs')->willReturn($inputs($asset));

            return $context;
        };

        $this->assertTrue($action->evaluateIf($ifContext($pendingAsset)));
        $this->assertFalse($action->evaluateIf($ifContext($notPendingAsset)));
        $this->assertFalse($action->evaluateIf($ifContext($noSourceAsset)));

        $runContext = $this->createMock(RunContext::class);
        $runContext->method('getInputs')->willReturn($inputs($pendingAsset));
        $action->handle($runContext);
    }

    public function testASourceRemovedAtItsUrlFailsTheImportJob(): void
    {
        [$ws] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $em = self::getEntityManager();
        $source = $this->createUrlFile($ws);
        $source->setImportPending(true);
        $asset = $this->createAsset(['workspace' => $ws, 'no_flush' => true]);
        $asset->setSource($source);
        $em->flush();

        $importer = $this->createMock(FileImporter::class);
        $importer->method('importFile')
            ->willThrowException(new RemoteFileNotFoundException($source, new \RuntimeException('HTTP/2 404')));
        $runContext = $this->createMock(RunContext::class);
        $runContext->method('getInputs')->willReturn(new Inputs(['assetId' => $asset->getId()]));
        $runContext->expects($this->once())->method('setEndStatus')->with(JobState::STATUS_FAILURE);

        new ImportSourceFileAction($importer, $em)->handle($runContext);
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

    /**
     * @param bool|null $importSource null for a run triggered before the input existed
     */
    private function loadIngestJobs(Workspace $workspace, ?bool $importSource): JobList
    {
        $inputs = [
            'assetId' => 'asset-id',
            'workspaceId' => $workspace->getId(),
        ];
        if (null !== $importSource) {
            $inputs[AssetIngestWorkflowEvent::IMPORT_SOURCE_INPUT] = $importSource;
        }

        return self::getService(WorkflowRepositoryInterface::class)
            ->loadWorkflowByName(
                AssetIngestWorkflowEvent::getWorkflowName($workspace->getId()),
                new WorkflowEvent(AssetIngestWorkflowEvent::EVENT, $inputs),
            )
            ->getJobs();
    }

    private static function getContentCheckJobId(WorkspaceDefaults $defaults): string
    {
        return ContentCheckIntegration::getName().':'.$defaults->integrations['contentCheck']->getId();
    }

    private function getAnalyzerJobId(WorkspaceIntegration $integration): string
    {
        return FileAnalyzerIntegration::getName().':'.$integration->getId();
    }

    /**
     * @return array{url: string, originalName: string, type: string, isPrivate: bool, importFile: bool}
     */
    private static function importedSourceFile(): array
    {
        return [
            'url' => 'https://cdn.example.com/remote.jpg',
            'originalName' => 'remote.jpg',
            'type' => 'image/jpeg',
            'isPrivate' => false,
            'importFile' => true,
        ];
    }

    /**
     * @return string[]
     */
    private function getTriggeredJobIds(): array
    {
        $ids = [];
        foreach ($this->queue->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof JobConsumer) {
                $ids[] = $message->getJobId();
            }
        }

        return $ids;
    }

    /**
     * @return string[]
     */
    private function getImportedFileIds(): array
    {
        $ids = [];
        foreach ($this->queue->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof ImportFile) {
                $ids[] = $message->getFileId();
            }
        }

        return $ids;
    }
}
