<?php

declare(strict_types=1);

namespace App\Tests\Functional\File;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\MessengerBundle\Transport\TestTransport;
use Alchemy\StorageBundle\Storage\FileStorageManager;
use Alchemy\StorageBundle\Upload\ContentTypeDetector;
use Alchemy\StorageBundle\Upload\FileValidator;
use Alchemy\Workflow\Executor\EnvContainer;
use Alchemy\Workflow\Executor\RunContext;
use Alchemy\Workflow\Message\JobConsumer;
use Alchemy\Workflow\Repository\WorkflowRepositoryInterface;
use Alchemy\Workflow\State\Inputs;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\Outputs;
use Alchemy\Workflow\State\Repository\StateRepositoryInterface;
use Alchemy\WorkflowBundle\Doctrine\DoctrineStateRepository;
use App\Api\Mapper\Output\FileOutputMapper;
use App\Api\Model\Output\FileOutput;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetStatusEnum;
use App\Entity\Core\File;
use App\Entity\Core\FileAnalysisStateEnum;
use App\Entity\Core\Workspace;
use App\Entity\Integration\WorkspaceIntegration;
use App\Entity\Workflow\WorkflowState;
use App\Integration\Core\ContentCheck\ContentCheckAction;
use App\Integration\Core\ContentCheck\ContentCheckIntegration;
use App\Integration\Core\FileAnalyzer\FileAnalyzerAction;
use App\Integration\Core\FileAnalyzer\FileAnalyzerIntegration;
use App\Integration\Core\ReadMetadata\ReadMetadataIntegration;
use App\Integration\IntegrationManager;
use App\Integration\WorkflowHelper;
use App\Notification\ExceptionNotifier;
use App\Service\Asset\FileFetcher;
use App\Service\Asset\QuarantineResolver;
use App\Service\Asset\WorkspaceAssetIngester;
use App\Service\Workflow\Event\AssetIngestWorkflowEvent;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Rendition\RenditionTestTrait;
use App\Tests\Functional\InterceptedTransports;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * The Content Check integration of the asset ingest: the content of the source file
 * against its declared type (see ContentTypeDetectorTest for the detection).
 */
final class FileContentCheckTest extends AbstractDataboxTestCase
{
    use RenditionTestTrait;

    private const string EDITOR = KeycloakClientTestMock::USER_UID;
    private const string HTML = '<!DOCTYPE html><html><body><script>alert(document.cookie)</script></body></html>';
    private const string PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\xdac\xf8\xcf\xc0\xf0\x1f\x00\x05\x00\x01\xff\x89\x99=\x1d\x00\x00\x00\x00IEND\xaeB`\x82";
    private const string PDF = "%PDF-1.4\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";

    private Outputs $outputs;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
    }

    public function testHtmlDeclaredAsAnImageIsRejected(): void
    {
        [$ws] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $asset = $this->createAssetWithSource($ws, self::HTML, 'image/jpeg', 'photo.jpg');

        $context = $this->checkContent($asset);

        $this->assertSame(JobState::STATUS_FAILURE, $context->getEndStatus());
        $file = $this->reloadSource($asset);
        $this->assertTrue($file->isContentRejected());
        $this->assertFalse($file->isAccepted());
        $this->assertSame('text/html', $file->getDetectedType());
        $this->assertSame('image/jpeg', $file->getType(), 'the declared type is kept');
        $this->assertSame(FileAnalysisStateEnum::Failed, $file->getAnalysisState());
        $this->assertSame('Declared type "image/jpeg", content is "text/html"', $file->getAnalysis()->getMessage());
        $this->assertSame(AssetStatusEnum::Quarantined, $this->reloadAsset($asset)->getStatus());

        $output = $this->transform($this->reloadSource($asset));
        $this->assertNull($output->getUrl(), 'the content is not served');
        $this->assertFalse($output->accepted, 'refused even when the workspace does not enforce the analysis');
        $this->assertSame('Declared type "image/jpeg", content is "text/html"', $output->analysis['message'] ?? null);
    }

    public function testImageDeclaredAsAnImageIsAccepted(): void
    {
        [$ws] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $asset = $this->createAssetWithSource($ws, self::PNG, 'image/png', 'pixel.png');

        $context = $this->checkContent($asset);

        $this->assertNull($context->getEndStatus());
        $file = $this->reloadSource($asset);
        $this->assertFalse($file->isContentRejected());
        $this->assertTrue($file->isAccepted());
        $this->assertSame('image/png', $file->getDetectedType());
        $this->assertSame(FileAnalysisStateEnum::NotAnalyzed, $file->getAnalysisState(), 'left to the analyzers');
        $this->assertNotNull($this->transform($file)->getUrl());
        $this->assertSame(AssetStatusEnum::Accepted, $this->reloadAsset($asset)->getStatus());
    }

    public function testPlaylistIsRejected(): void
    {
        [$ws] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $asset = $this->createAssetWithSource($ws, "#EXTM3U\n#EXTINF:10,\nhttp://169.254.169.254/latest/meta-data/\n", 'video/mp4', 'video.mp4');

        $context = $this->checkContent($asset);

        $this->assertSame(JobState::STATUS_FAILURE, $context->getEndStatus());
        $file = $this->reloadSource($asset);
        $this->assertTrue($file->isContentRejected());
        $this->assertStringContainsString('HLS playlist', $file->getAnalysis()->getMessage());
        $this->assertSame(AssetStatusEnum::Quarantined, $this->reloadAsset($asset)->getStatus());
    }

    public function testTypeNotAllowedIsRejected(): void
    {
        [$ws] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $asset = $this->createAssetWithSource($ws, self::PNG, 'image/jpeg', 'photo.jpg');

        $context = $this->checkContent($asset, 'image/jpeg(.jpg)');

        $this->assertSame(JobState::STATUS_FAILURE, $context->getEndStatus());
        $file = $this->reloadSource($asset);
        $this->assertSame('image/png', $file->getDetectedType());
        $this->assertStringContainsString('File type "image/png" with extension "jpg" is not allowed', $file->getAnalysis()->getMessage());
    }

    public function testAnAnalysisDoesNotAcceptARejectedContent(): void
    {
        [$ws] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $integration = $this->createAnalyzerIntegration($ws);
        $asset = $this->createAssetWithSource($ws, self::HTML, 'image/jpeg', 'photo.jpg');
        $this->checkContent($asset);

        $context = $this->createRunContext([
            'assetId' => $asset->getId(),
            'integrationId' => $integration->getId(),
            'rerun' => true,
        ]);
        /** @var FileAnalyzerAction $analyzer */
        $analyzer = self::getService(FileAnalyzerAction::class);
        $analyzer->doHandle($context);

        $this->assertSame(JobState::STATUS_FAILURE, $context->getEndStatus());
        $file = $this->reloadSource($asset);
        $this->assertTrue($file->isContentRejected());
        $this->assertFalse($file->isAccepted());
        $this->assertSame('Declared type "image/jpeg", content is "text/html"', $file->getAnalysis()->getMessage(), 'the refusal is not replaced');
        $this->assertSame(AssetStatusEnum::Quarantined, $this->reloadAsset($asset)->getStatus());
    }

    public function testBypassIsKeptByTheNextCheck(): void
    {
        [$ws] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $asset = $this->createAssetWithSource($ws, self::HTML, 'image/jpeg', 'photo.jpg');
        $this->checkContent($asset);

        self::getEntityManager()->clear();
        $this->jsonRequest('POST', '/assets/'.$asset->getId().'/quarantine-bypass', KeycloakClientTestMock::ADMIN_UID, []);
        $this->assertResponseIsSuccessful();

        $context = $this->checkContent($asset);

        $this->assertNull($context->getEndStatus());
        $file = $this->reloadSource($asset);
        $this->assertFalse($file->isContentRejected());
        $this->assertTrue($file->isAccepted());
        $this->assertSame(FileAnalysisStateEnum::Bypassed, $file->getAnalysisState());
        $this->assertSame(AssetStatusEnum::Accepted, $this->reloadAsset($asset)->getStatus());
    }

    public function testNoIntegrationRunsAfterARejection(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $contentCheckJobId = self::getContentCheckJobId($defaults->integrations['contentCheck']);
        $this->createAnalyzerIntegration($ws, $defaults->integrations['contentCheck']);
        $asset = $this->createAssetWithSource($ws, self::HTML, 'image/jpeg', 'photo.jpg');

        $this->ingest($asset);

        $workflow = self::getEntityManager()->getRepository(WorkflowState::class)->findOneBy(['asset' => $asset->getId()]);
        $stateRepository = self::getService(StateRepositoryInterface::class);
        $this->assertSame(JobState::STATUS_FAILURE, $stateRepository->getLastJobState($workflow->getId(), $contentCheckJobId)->getStatus());

        // The source is stored: the run has no import job
        $this->assertSame([$contentCheckJobId], $this->getJobsRan($workflow, $ws), 'no rendition nor analysis ran');
        $this->assertTrue($this->reloadSource($asset)->isContentRejected());
        $outputs = $stateRepository->getLastJobState($workflow->getId(), $contentCheckJobId)->getOutputs()->getArrayCopy();
        $this->assertSame('Declared type "image/jpeg", content is "text/html"', $outputs['refusal'] ?? null);
    }

    public function testTheJobOutputsTheDetectedType(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $contentCheck = $defaults->integrations['contentCheck'];
        $this->disableIntegrationsBut($defaults->integrations, $contentCheck);
        $asset = $this->createAssetWithSource($ws, self::PNG, 'image/png', 'pixel.png');

        $this->ingest($asset);

        $jobState = $this->getLastJobState($asset, self::getContentCheckJobId($contentCheck));
        $this->assertSame(JobState::STATUS_SUCCESS, $jobState->getStatus());
        $outputs = $jobState->getOutputs()->getArrayCopy();
        $this->assertSame('image/png', $outputs['detectedType'] ?? null);
        $this->assertNull($outputs['refusal'] ?? null);
    }

    public function testAnAssetWithoutSourceIsNotChecked(): void
    {
        [$ws] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $asset = $this->createAsset(['workspace' => $ws, 'ownerId' => self::EDITOR]);

        $context = $this->checkContent($asset);

        $this->assertNull($context->getEndStatus());
        $this->assertSame('The asset has no source file.', $this->getOutput('skipped'));
    }

    public function testAcceptingTheDetectedTypeResumesTheWorkflow(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $contentCheck = $defaults->integrations['contentCheck'];
        $this->disableIntegrationsBut($defaults->integrations, $contentCheck);
        $analyzerJobId = WorkflowHelper::getJobIdPrefix(self::getService(IntegrationManager::class)->getIntegrationConfiguration(
            $this->createAnalyzerIntegration($ws, $contentCheck)
        ));
        $contentCheckJobId = self::getContentCheckJobId($contentCheck);
        $asset = $this->createAssetWithSource($ws, self::PDF, 'image/jpeg', 'document.jpg');
        $this->ingest($asset);
        $this->assertTrue($this->reloadSource($asset)->isContentRejected());
        $this->assertNull($this->getLastJobState($asset, $analyzerJobId));
        // Job states are dated to the second: the rerun must come after the first run
        self::getEntityManager()->getConnection()->executeStatement('UPDATE job_state SET triggered_at = :date', [
            'date' => new \DateTimeImmutable('-1 hour')->format('Y-m-d H:i:s'),
        ]);
        /** @var DoctrineStateRepository $stateRepository */
        $stateRepository = self::getService(StateRepositoryInterface::class);
        $stateRepository->flush();

        $jobQueues = InterceptedTransports::intercept(self::getContainer(), 'p2', 'heavy', 'heavy_low');

        $this->assertNull(self::getService(QuarantineResolver::class)->acceptDetectedType($this->reloadAsset($asset)));

        // Run the queued check as a worker does, without the states the request cached
        $jobs = array_filter($jobQueues->getSent(), static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof JobConsumer);
        $this->assertCount(1, $jobs, 'the content check is queued again');
        InterceptedTransports::stop(self::getContainer(), 'p2', 'heavy', 'heavy_low');
        $stateRepository->flush();
        foreach ($jobs as $envelope) {
            self::getService(MessageBusInterface::class)->dispatch($envelope->getMessage(), $envelope->all(TransportNamesStamp::class));
        }
        $stateRepository->flush();

        $file = $this->reloadSource($asset);
        $this->assertSame('application/pdf', $file->getType());
        $this->assertSame('document.pdf', $file->getOriginalName());
        $this->assertSame('pdf', $file->getExtension());
        $this->assertStringEndsWith('.jpg', $file->getPath(), 'the stored object is not renamed');
        $this->assertFalse($file->isContentRejected());
        $this->assertSame(AssetStatusEnum::Accepted, $this->reloadAsset($asset)->getStatus());

        $this->assertCount(1, self::getEntityManager()->getRepository(WorkflowState::class)->findBy(['asset' => $asset->getId()]), 'the workflow is resumed, not run again');
        $jobState = $this->getLastJobState($asset, $contentCheckJobId);
        $this->assertSame(JobState::STATUS_SUCCESS, $jobState->getStatus(), 'the content check was run again');
        $this->assertSame('application/pdf', $jobState->getOutputs()->getArrayCopy()['detectedType'] ?? null);
        $this->assertNotNull($this->getLastJobState($asset, $analyzerJobId), 'the analysis waiting for the check ran');
    }

    public function testNoCheckInAWorkspaceWithoutTheIntegration(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $em = self::getEntityManager();
        $contentCheck = $defaults->integrations['contentCheck'];
        foreach ($defaults->integrations as $integration) {
            $integration->getNeeds()->removeElement($contentCheck);
        }
        $em->remove($contentCheck);
        $em->flush();
        $asset = $this->createAssetWithSource($ws, self::HTML, 'image/jpeg', 'photo.jpg');

        $this->ingest($asset);

        $workflow = $em->getRepository(WorkflowState::class)->findOneBy(['asset' => $asset->getId()]);
        $ran = $this->getJobsRan($workflow, $ws);
        $this->assertSame([], array_values(array_filter($ran, static fn (string $jobId): bool => str_starts_with($jobId, ContentCheckIntegration::NAME.':'))), 'no content check');
        $this->assertContains(sprintf('%s:%s:extract', ReadMetadataIntegration::NAME, $defaults->integrations['readMetadata']->getId()), $ran);
        $file = $this->reloadSource($asset);
        $this->assertFalse($file->isContentRejected());
        $this->assertNull($file->getDetectedType());
        $this->assertNotSame(AssetStatusEnum::Quarantined, $this->reloadAsset($asset)->getStatus());
    }

    public function testFixMimeTypeReplacesAnOpaqueBinaryType(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $this->enableFixMimeType($defaults->integrations['contentCheck']);
        $asset = $this->createAssetWithSource($ws, self::readJpeg(), 'application/octet-stream', 'photo.jpg');

        $context = $this->checkContent($asset);

        $this->assertNull($context->getEndStatus());
        $this->assertSame('image/jpeg', $this->getOutput('correctedType'));
        $this->assertSame('image/jpeg', $this->getOutput('detectedType'));
        $file = $this->reloadSource($asset);
        $this->assertSame('image/jpeg', $file->getType());
        $this->assertFalse($file->isContentRejected());
    }

    public function testFixMimeTypeGivesTheFileTheExtensionOfItsType(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $this->enableFixMimeType($defaults->integrations['contentCheck']);
        $asset = $this->createAssetWithSource($ws, self::readJpeg(), 'application/octet-stream', 'photo.bin');

        $this->checkContent($asset);

        $this->assertSame('image/jpeg', $this->getOutput('correctedType'));
        $file = $this->reloadSource($asset);
        $this->assertSame('image/jpeg', $file->getType());
        $this->assertSame('jpg', $file->getExtension());
        $this->assertSame('photo.jpg', $file->getOriginalName());
    }

    public function testFixMimeTypeAcceptsAnAllowedContentOfAnotherFamily(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $this->enableFixMimeType($defaults->integrations['contentCheck']);
        $asset = $this->createAssetWithSource($ws, self::PDF, 'image/jpeg', 'document.pdf');

        $context = $this->checkContent($asset, 'image/jpeg(.jpg),application/pdf(.pdf)');

        $this->assertNull($context->getEndStatus());
        $this->assertSame('application/pdf', $this->getOutput('correctedType'));
        $this->assertNull($this->getOutput('refusal'));
        $file = $this->reloadSource($asset);
        $this->assertSame('application/pdf', $file->getType());
        $this->assertSame('application/pdf', $file->getDetectedType());
        $this->assertFalse($file->isContentRejected());
        $this->assertSame(AssetStatusEnum::Accepted, $this->reloadAsset($asset)->getStatus());
    }

    public function testFixMimeTypeStillRefusesAContentNotAllowed(): void
    {
        [$ws, $defaults] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $this->enableFixMimeType($defaults->integrations['contentCheck']);
        $asset = $this->createAssetWithSource($ws, self::PDF, 'image/jpeg', 'document.pdf');

        $context = $this->checkContent($asset, 'image/jpeg(.jpg)');

        $this->assertSame(JobState::STATUS_FAILURE, $context->getEndStatus());
        $this->assertNull($this->getOutput('correctedType'));
        $file = $this->reloadSource($asset);
        $this->assertTrue($file->isContentRejected());
        $this->assertSame('image/jpeg', $file->getType(), 'the declared type is kept');
        $this->assertStringContainsString('File type "application/pdf" with extension "pdf" is not allowed', $file->getAnalysis()->getMessage());
        $this->assertSame(AssetStatusEnum::Quarantined, $this->reloadAsset($asset)->getStatus());
    }

    public function testTypeIsNeverChangedWithoutFixMimeType(): void
    {
        [$ws] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $asset = $this->createAssetWithSource($ws, self::readJpeg(), 'application/octet-stream', 'photo.jpg');

        $context = $this->checkContent($asset);

        $this->assertNull($context->getEndStatus());
        $this->assertNull($this->getOutput('correctedType'));
        $file = $this->reloadSource($asset);
        $this->assertSame('application/octet-stream', $file->getType());
        $this->assertSame('image/jpeg', $file->getDetectedType());
    }

    public function testDirectUploadOfANotAllowedTypeIsRefused(): void
    {
        // Read by a container booted after it is set
        $_ENV['ALLOWED_FILE_TYPES'] = $_SERVER['ALLOWED_FILE_TYPES'] = 'image/jpeg(.jpg,.jpeg)';
        try {
            self::ensureKernelShutdown();
            // bootKernel() reuses a kernel, even shut down
            static::$kernel = null;
            self::bootKernel();
            [$ws] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);

            $response = static::createClient()->request('POST', '/assets', [
                'headers' => [
                    'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(self::EDITOR),
                ],
                'json' => [
                    'workspace' => '/workspaces/'.$ws->getId(),
                ],
                'extra' => [
                    'files' => [
                        'file' => new UploadedFile(__DIR__.'/../../fixtures/files/alchemy.png', 'alchemy.png', 'image/png'),
                    ],
                ],
            ]);
            $this->assertResponseStatusCodeSame(400);
            $this->assertStringContainsString('File type "image/png" with extension "png" is not allowed', $response->toArray(false)['detail'] ?? '');
        } finally {
            unset($_ENV['ALLOWED_FILE_TYPES'], $_SERVER['ALLOWED_FILE_TYPES']);
        }
    }

    public function testDirectUploadOfAWmaIsStoredAsAudio(): void
    {
        [$ws] = $this->createWorkspaceWithDefaults('ws-a', self::EDITOR);
        $path = tempnam(sys_get_temp_dir(), 'wma');
        // The ASF Header Object GUID: libmagic names the container only ("video/x-ms-asf")
        file_put_contents($path, "\x30\x26\xB2\x75\x8E\x66\xCF\x11\xA6\xD9\x00\xAA\x00\x62\xCE\x6C\xEE\x01\x00\x00\x00\x00\x00\x00\x05\x00\x00\x00\x01\x02");

        try {
            $response = static::createClient()->request('POST', '/assets', [
                'headers' => [
                    'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(self::EDITOR),
                ],
                'json' => [
                    'workspace' => '/workspaces/'.$ws->getId(),
                ],
                'extra' => [
                    'files' => [
                        'file' => new UploadedFile($path, 'song.wma', 'video/x-ms-asf'),
                    ],
                ],
            ]);
            $this->assertResponseStatusCodeSame(201);
        } finally {
            @unlink($path);
        }

        $em = self::getEntityManager();
        $em->clear();
        $file = $em->find(Asset::class, $response->toArray()['id'])->getSource();
        $this->assertSame('audio/x-ms-wma', $file->getType());
        $this->assertSame('wma', $file->getExtension());
        $this->assertStringEndsWith('.wma', $file->getPath());
    }

    private function createAssetWithSource(Workspace $workspace, string $content, string $type, string $name): Asset
    {
        $em = self::getEntityManager();
        $path = sprintf('test/%s.%s', uniqid(), pathinfo($name, PATHINFO_EXTENSION));
        self::getService(FileStorageManager::class)->store($path, $content);

        $file = new File();
        $file->setWorkspace($workspace);
        $file->setStorage(File::STORAGE_S3_MAIN);
        $file->setPath($path);
        $file->setType($type);
        $file->setOriginalName($name);
        $file->setExtension(pathinfo($name, PATHINFO_EXTENSION));
        $file->setSize(strlen($content));
        $em->persist($file);

        $asset = $this->createAsset(['workspace' => $workspace, 'ownerId' => self::EDITOR, 'no_flush' => true]);
        $asset->setSource($file);
        $em->flush();

        return $asset;
    }

    private function checkContent(Asset $asset, string $allowedFileTypes = ''): RunContext
    {
        $em = self::getEntityManager();
        $integration = $em->getRepository(WorkspaceIntegration::class)->findOneBy([
            'workspace' => $asset->getWorkspace()->getId(),
            'integration' => ContentCheckIntegration::NAME,
        ]);

        $action = new ContentCheckAction(
            self::getService(FileFetcher::class),
            new FileValidator($allowedFileTypes),
            new ContentTypeDetector(),
        );
        $action->setEntityManager($em);
        $action->setIntegrationManager(self::getService(IntegrationManager::class));
        $action->setExceptionNotifier(self::getService(ExceptionNotifier::class));
        $context = $this->createRunContext([
            'assetId' => $asset->getId(),
            'integrationId' => $integration->getId(),
        ]);
        $action->handle($context);

        return $context;
    }

    /**
     * @param array<string, WorkspaceIntegration> $integrations
     */
    private function disableIntegrationsBut(array $integrations, WorkspaceIntegration $kept): void
    {
        foreach ($integrations as $integration) {
            if ($integration !== $kept) {
                $integration->setEnabled(false);
            }
        }
        self::getEntityManager()->flush();
    }

    private function getLastJobState(Asset $asset, string $jobId): ?JobState
    {
        $workflow = self::getEntityManager()->getRepository(WorkflowState::class)->findOneBy(['asset' => $asset->getId()]);
        $this->assertNotNull($workflow);

        return self::getService(StateRepositoryInterface::class)->getLastJobState($workflow->getId(), $jobId);
    }

    private function enableFixMimeType(WorkspaceIntegration $integration): void
    {
        $integration->setConfig(['fixMimeType' => true]);
        self::getEntityManager()->persist($integration);
        self::getEntityManager()->flush();
    }

    private static function readJpeg(): string
    {
        return file_get_contents(__DIR__.'/../../fixtures/files/Metadata_test_file.jpg');
    }

    private static function getContentCheckJobId(WorkspaceIntegration $integration): string
    {
        return ContentCheckIntegration::NAME.':'.$integration->getId();
    }

    private function ingest(Asset $asset): void
    {
        /** @var TestTransport $transport */
        $transport = self::getContainer()->get('messenger.transport.p2');
        $transport->intercept(false);
        self::getService(WorkspaceAssetIngester::class)->ingestAsset($asset, null);
    }

    /**
     * @return string[] the IDs of the jobs of the run having a state
     */
    private function getJobsRan(WorkflowState $workflow, Workspace $workspace): array
    {
        $stateRepository = self::getService(StateRepositoryInterface::class);
        $jobIds = self::getService(WorkflowRepositoryInterface::class)
            ->loadWorkflowByName(AssetIngestWorkflowEvent::getWorkflowName($workspace->getId()), $workflow->getWorkflowState()->getEvent())
            ->getJobIds();

        return array_values(array_filter($jobIds, static fn (string $jobId): bool => null !== $stateRepository->getLastJobState($workflow->getId(), $jobId)));
    }

    /**
     * @param array<string, mixed> $inputs
     */
    private function createRunContext(array $inputs): RunContext
    {
        return new RunContext(
            new JobState('workflow-id', 'job-id', JobState::STATUS_RUNNING),
            new NullOutput(),
            new Inputs($inputs),
            new EnvContainer(),
            $this->outputs = new Outputs(),
        );
    }

    /**
     * An output of the last job run by checkContent(), null when not set.
     */
    private function getOutput(string $key): mixed
    {
        return $this->outputs->getArrayCopy()[$key] ?? null;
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

    /**
     * Maps the file as embedded in a rendition, where the URL only depends on the content check:
     * as the root resource, a source file needs a reader of the rendition used as source.
     */
    private function transform(File $file): FileOutput
    {
        /** @var FileOutput $output */
        $output = self::getService(FileOutputMapper::class)->map($file, ['groups' => []]);

        return $output;
    }
}
