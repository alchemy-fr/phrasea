<?php

declare(strict_types=1);

namespace App\Tests\Functional\Integration\RemoteInbox;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\NotifierBundle\Channel\ChannelType;
use Alchemy\NotifierBundle\Message\SendEmailNotification;
use Alchemy\NotifierBundle\Message\SendNotification;
use Alchemy\NotifierBundle\Notification\NotificationRenderer;
use Alchemy\NotifierBundle\NotifierState;
use App\Consumer\Handler\Import\DispatchAssetImport;
use App\Consumer\Handler\Import\ImportAssetEntry;
use App\Consumer\Handler\Import\ImportAssetEntryHandler;
use App\Consumer\Handler\Import\NotifyAssetImportFailed;
use App\Consumer\Handler\Import\NotifyAssetImportFailedHandler;
use App\Consumer\Handler\RemoteInbox\DispatchDueRemoteInboxes;
use App\Consumer\Handler\RemoteInbox\DispatchDueRemoteInboxesHandler;
use App\Consumer\Handler\RemoteInbox\FinalizeRemoteInboxImport;
use App\Consumer\Handler\RemoteInbox\FinalizeRemoteInboxImportHandler;
use App\Consumer\Handler\RemoteInbox\PollRemoteInbox;
use App\Consumer\Handler\RemoteInbox\PollRemoteInboxHandler;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetImport;
use App\Entity\Core\Workspace;
use App\Entity\Integration\RemoteInboxFile;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Core\RemoteInbox\RemoteInboxConnector;
use App\Integration\Core\RemoteInbox\RemoteInboxIntegration;
use App\Integration\Core\RemoteInbox\RemoteInboxPoller;
use App\Integration\IntegrationManager;
use App\Model\AssetImportStatusEnum;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Import\AssetImportTestTrait;
use Symfony\Component\Filesystem\Filesystem;

/**
 * The server of the supplier is a local directory (see LocalRemoteFilesystemFactory); the
 * messages are consumed by calling their handlers.
 */
final class RemoteInboxTest extends AbstractDataboxTestCase
{
    use AssetImportTestTrait;

    private const string PNG = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==';

    private string $remoteDir;
    private Workspace $workspace;

    protected function setUp(): void
    {
        parent::setUp();
        $this->interceptQueues();
        $this->remoteDir = sys_get_temp_dir().'/remote-inbox-'.bin2hex(random_bytes(6));
        mkdir($this->remoteDir);
        [$this->workspace] = $this->createWorkspaceWithDefaults('ws-inbox', self::OWNER);
    }

    protected function tearDown(): void
    {
        new Filesystem()->remove($this->remoteDir);
        parent::tearDown();
    }

    public function testStableFilesAreImportedWithTheirSidecarsThenMoved(): void
    {
        $integration = $this->createInbox();
        $this->deliver('in/acme/a.png', self::png());
        $this->deliver('in/acme/a.png.json', '{"externalId": "EXT-A"}');
        $this->deliver('in/acme/a.png.sha256', hash('sha256', self::png()).'  a.png');
        // Still being written
        $this->deliver('in/acme/b.png', self::png(), age: 5);
        $this->deliver('in/acme/c.png.part', 'partial');

        $this->assertSame(['taken' => 1, 'retried' => 0], $this->poll($integration));

        $import = $this->findInboxImport($integration);
        $this->assertSame(self::OWNER, $import->getOwnerId());
        $this->assertStringStartsWith('inbox-', $import->getOriginalName());

        $this->consumeImportMessages();
        $import = $this->findImport($import->getId());
        $this->assertSame(AssetImportStatusEnum::Completed, $import->getStatus());
        $this->assertSame(1, $import->getCreated());

        $asset = $this->findInboxAsset('acme/a.png');
        $this->assertSame('EXT-A', $asset->getExternalId());
        $this->assertSame('a.png', $asset->getSource()->getOriginalName());
        $this->assertSame('sha256:'.hash('sha256', self::png()), $asset->getSource()->getExpectedChecksum());
        $this->assertSame('acme', $asset->getReferenceCollection()?->getName());

        $processed = 'processed/'.date('Y-m-d').'/acme/';
        $this->assertRemoteFiles([
            'in/acme/b.png',
            'in/acme/c.png.part',
            $processed.'a.png',
            $processed.'a.png.json',
            $processed.'a.png.sha256',
        ]);
        // Only the file still being written is tracked
        $this->assertSame(['in/acme/b.png' => RemoteInboxFile::STATUS_PENDING], $this->getTrackedFiles($integration));

        $this->assertSame([], $this->getQueuedMessagesOfClass($this->p2Queue, NotifyAssetImportFailed::class));
        $this->assertCount(1, $this->getQueuedMessagesOfClass($this->p2Queue, FinalizeRemoteInboxImport::class));
    }

    public function testTheInboxesArePolledEveryPollInterval(): void
    {
        $integration = $this->createInbox(['pollInterval' => 10]);
        $disabled = $this->createInbox();
        $disabled->setEnabled(false);
        self::getEntityManager()->flush();
        $dispatch = fn (): array => array_map(
            static fn (PollRemoteInbox $m): string => $m->integrationId,
            $this->getQueuedMessagesOfClass($this->p2Queue, PollRemoteInbox::class),
        );

        self::getService(DispatchDueRemoteInboxesHandler::class)(new DispatchDueRemoteInboxes());
        $this->assertSame([$integration->getId()], $dispatch());

        $this->poll($integration);
        self::getService(DispatchDueRemoteInboxesHandler::class)(new DispatchDueRemoteInboxes());
        $this->assertCount(1, $dispatch());

        $info = self::getService(IntegrationManager::class)->getIntegrationConfigInfo(
            self::getEntityManager()->find(WorkspaceIntegration::class, $integration->getId())
        );
        $this->assertNotSame('Never', $info[0]['value']);
        $this->assertStringEndsWith('/workspaces/'.$this->workspace->getId().'/manage/imports', $info[2]['value']);
    }

    public function testAPollWaitingInTheQueueIsNotQueuedAgain(): void
    {
        $integration = $this->createInbox();
        $dispatcher = self::getService(DispatchDueRemoteInboxesHandler::class);
        $poller = self::getService(RemoteInboxPoller::class);

        $dispatcher(new DispatchDueRemoteInboxes());
        $dispatcher(new DispatchDueRemoteInboxes());
        $messages = $this->getQueuedMessagesOfClass($this->p2Queue, PollRemoteInbox::class);
        $this->assertCount(1, $messages);
        $this->assertTrue($poller->isPollQueued($integration, new \DateTimeImmutable()));
        // A message lost on the way does not stop the polls for good
        $this->assertFalse($poller->isPollQueued($integration, new \DateTimeImmutable('+2 hours')));

        self::getService(PollRemoteInboxHandler::class)($messages[0]);
        $this->assertFalse($poller->isPollQueued($integration, new \DateTimeImmutable()));
    }

    public function testAFileWhoseSizeChangedWaitsForTheNextPoll(): void
    {
        $integration = $this->createInbox();
        $this->deliver('in/a.png', 'growing', age: 30);
        $this->assertSame(0, $this->poll($integration)['taken']);

        // Unmodified for long enough, as some servers tell, but bigger
        $this->deliver('in/a.png', self::png(), age: 100);
        $this->assertSame(0, $this->poll($integration)['taken']);
        $this->assertSame(1, $this->poll($integration)['taken']);
    }

    public function testAManifestImportsItsFilesTogetherAndReportsTheErrors(): void
    {
        self::getService(NotifierState::class)->setEnabled(true);
        $integration = $this->createInbox([
            'name' => 'Supplier ACME',
            'notify' => ['emails' => ['dam@example.com']],
            'mapping' => [
                ['field' => 'Reference', 'target' => 'externalId'],
            ],
        ]);
        $md5 = md5(self::png());
        $this->deliver('in/batch/manifest.csv', implode("\n", [
            'file;Reference;checksum',
            'a.png;REF-A;md5:'.$md5,
            'b.png;REF-B;md5:'.str_repeat('0', 32),
            'c.png;REF-C;',
        ]));
        $this->deliver('in/batch/a.png', self::png());
        $this->deliver('in/batch/b.png', self::png());

        // c.png is missing: the manifest waits for it
        $this->assertSame(0, $this->poll($integration)['taken']);
        $this->assertNull(self::getEntityManager()->getRepository(AssetImport::class)->findOneBy(['integration' => $integration->getId()]));

        $this->deliver('in/batch/c.png', self::png());
        $this->assertSame(3, $this->poll($integration)['taken']);
        $import = $this->findInboxImport($integration);
        $this->assertSame('batch/manifest.csv', $import->getOriginalName());

        $this->consumeImportMessages();
        $import = $this->findImport($import->getId());
        $this->assertSame(AssetImportStatusEnum::Completed, $import->getStatus());
        $this->assertSame(2, $import->getCreated());
        $this->assertSame(1, $import->getFailed());
        $this->assertSame('REF-A', $this->findInboxAsset('batch/a.png')->getExternalId());

        $finalize = $this->getQueuedMessagesOfClass($this->p2Queue, FinalizeRemoteInboxImport::class);
        $this->assertCount(1, $finalize);
        self::getService(FinalizeRemoteInboxImportHandler::class)($finalize[0]);

        $failed = 'failed/'.date('Y-m-d').'/batch/';
        $processed = 'processed/'.date('Y-m-d').'/batch/';
        $this->assertRemoteFiles([
            $failed.'b.png',
            $failed.'b.png.error.txt',
            $failed.'manifest.csv',
            $failed.'manifest.csv.error.txt',
            $failed.'manifest.csv.errors.csv',
            $processed.'a.png',
            $processed.'c.png',
        ]);
        $this->assertStringStartsWith('Checksum mismatch: expected md5:000', $this->readRemote($failed.'b.png.error.txt'));
        $errors = $this->readRemote($failed.'manifest.csv.errors.csv');
        $this->assertStringContainsString('batch/b.png', $errors);
        $this->assertStringContainsString('Checksum mismatch', $errors);
        $this->assertSame([
            'in/batch/b.png' => RemoteInboxFile::STATUS_FAILED,
            'in/batch/manifest.csv' => RemoteInboxFile::STATUS_FAILED,
        ], $this->getTrackedFiles($integration));

        // Told once, to the owner and to the addresses of the profile
        $notify = $this->getQueuedMessagesOfClass($this->p2Queue, NotifyAssetImportFailed::class);
        $this->assertCount(1, $notify);
        self::getService(NotifyAssetImportFailedHandler::class)($notify[0]);

        $selectors = [];
        foreach ($this->getQueuedMessagesOfClass($this->p2Queue, SendNotification::class) as $notification) {
            foreach ($notification->selectors as $selector) {
                if (NotifyAssetImportFailedHandler::TOPIC === $selector->topic?->topic) {
                    $selectors[] = $selector;
                }
            }
        }
        $this->assertCount(1, $selectors);
        $selector = $selectors[0];
        $this->assertSame([self::OWNER], $selector->userIds);
        $this->assertSame('completed', $selector->topic->params['status']);
        $this->assertSame(1, $selector->topic->params['failed']);
        $this->assertSame('Supplier ACME', $selector->topic->params['integrationName']);

        $emails = array_values(array_filter(
            $this->getQueuedMessagesOfClass($this->p2Queue, SendEmailNotification::class),
            static fn (SendEmailNotification $m): bool => NotifyAssetImportFailedHandler::TOPIC === $m->topic,
        ));
        $this->assertSame(['dam@example.com'], array_map(static fn (SendEmailNotification $m): string => $m->email, $emails));

        $renderer = self::getService(NotificationRenderer::class);
        $email = $renderer->render(NotifyAssetImportFailedHandler::TOPIC, ChannelType::Email, $emails[0]->params + ['recipient' => ['email' => 'dam@example.com']], 'en');
        $this->assertStringContainsString('batch/manifest.csv', $email->subject);
        $inApp = $renderer->render(NotifyAssetImportFailedHandler::TOPIC, ChannelType::InApp, $emails[0]->params, 'fr');
        $this->assertNotEmpty($inApp->body);
    }

    public function testAManifestWhoseFilesNeverCameIsSettledAfterItsTimeout(): void
    {
        $integration = $this->createInbox(['manifest' => ['timeout' => 1]]);
        $this->deliver('in/manifest.ndjson', '{"file": "a.png"}'."\n".'{"file": "missing.png"}');
        $this->deliver('in/a.png', self::png());

        $this->assertSame(0, $this->poll($integration)['taken']);
        $this->assertSame(1, $this->poll($integration, now: '+2 hours')['taken']);

        $this->consumeImportMessages();
        $import = $this->findInboxImport($integration);
        $this->assertSame(1, $import->getCreated());
        $this->assertSame(1, $import->getFailed());
    }

    public function testTheFilesOfAManifestStillBeingWrittenWaitForIt(): void
    {
        $integration = $this->createInbox([
            'mapping' => [
                ['field' => 'Reference', 'target' => 'externalId'],
            ],
        ]);
        $this->deliver('in/batch/a.png', self::png());
        $this->deliver('in/other.png', self::png());
        $this->deliver('in/batch/manifest.csv', "file;Reference\na.png;REF-A", age: 10);

        $this->assertSame(1, $this->poll($integration)['taken']);
        $this->assertSame([
            'in/batch/a.png' => RemoteInboxFile::STATUS_PENDING,
            'in/batch/manifest.csv' => RemoteInboxFile::STATUS_PENDING,
            'in/other.png' => RemoteInboxFile::STATUS_PROCESSING,
        ], $this->getTrackedFiles($integration));

        $this->assertSame(1, $this->poll($integration, now: '+5 minutes')['taken']);
        $import = self::getEntityManager()->getRepository(AssetImport::class)->findOneBy([
            'integration' => $integration->getId(),
            'originalName' => 'batch/manifest.csv',
        ]);
        $this->assertInstanceOf(AssetImport::class, $import);

        $this->consumeImportMessages();
        $this->assertSame('REF-A', $this->findInboxAsset('batch/a.png')->getExternalId());
    }

    public function testAFileOfAManifestExcludedByTheFiltersIsRefusedAtOnce(): void
    {
        $integration = $this->createInbox(['exclude' => ['\.tif$']]);
        $this->deliver('in/manifest.ndjson', '{"file": "a.png"}'."\n".'{"file": "b.tif"}');
        $this->deliver('in/a.png', self::png());
        $this->deliver('in/b.tif', 'TIFF');

        $this->assertSame(1, $this->poll($integration)['taken']);

        $failed = 'failed/'.date('Y-m-d').'/';
        $this->assertRemoteFiles(['in/a.png', 'in/manifest.ndjson', $failed.'b.tif', $failed.'b.tif.error.txt']);
        $this->assertStringContainsString('"exclude"', $this->readRemote($failed.'b.tif.error.txt'));
        $this->assertSame([
            'in/a.png' => RemoteInboxFile::STATUS_PROCESSING,
            'in/b.tif' => RemoteInboxFile::STATUS_FAILED,
            'in/manifest.ndjson' => RemoteInboxFile::STATUS_PROCESSING,
        ], $this->getTrackedFiles($integration));
    }

    public function testAnEntryOpensASingleConnectionToTheServer(): void
    {
        $integration = $this->createInbox();
        $this->deliver('in/a.png', self::png());
        $this->deliver('in/b.png', self::png());
        $this->assertSame(2, $this->poll($integration)['taken']);

        LocalRemoteFilesystemFactory::$connections = 0;
        $this->consumeImportMessages();

        $this->assertSame(2, LocalRemoteFilesystemFactory::$connections);
        $this->assertFalse($this->remoteExists('in/a.png'));
    }

    public function testAKeptFileIsTakenAgainOnlyOnceModified(): void
    {
        $integration = $this->createInbox(['onSuccess' => 'keep']);
        $this->deliver('in/a.png', self::png());

        $this->assertSame(1, $this->poll($integration)['taken']);
        $this->consumeImportMessages();
        $this->assertSame(['in/a.png' => RemoteInboxFile::STATUS_DONE], $this->getTrackedFiles($integration));
        $this->assertSame(0, $this->poll($integration)['taken']);

        $this->deliver('in/a.png', self::png().'modified', age: 200);
        $this->assertSame(1, $this->poll($integration)['taken']);
        $this->consumeImportMessages();

        // Same key: the asset already exists
        $imports = self::getEntityManager()->getRepository(AssetImport::class)->findBy(['integration' => $integration->getId()]);
        $this->assertCount(2, $imports);
        $this->assertContains(1, array_map(static fn (AssetImport $i): int => $i->getSkipped(), $imports));
        $this->assertTrue($this->remoteExists('in/a.png'));
    }

    public function testRetryFailedPutsTheFailedFilesBackInPlace(): void
    {
        $integration = $this->createInbox();
        $this->deliver('in/a.png', self::png());
        $this->deliver('in/a.png.sha256', 'not a checksum');

        // The sidecar cannot be read: refused at once
        $this->assertSame(0, $this->poll($integration)['taken']);
        $failed = 'failed/'.date('Y-m-d').'/';
        $this->assertRemoteFiles([$failed.'a.png', $failed.'a.png.error.txt', $failed.'a.png.sha256']);
        $this->assertStringContainsString('Invalid .sha256 sidecar', $this->readRemote($failed.'a.png.error.txt'));

        // Fixed by the supplier, then retried
        $this->deliver($failed.'a.png.sha256', hash('sha256', self::png()));
        $response = $this->apiRequest('POST', sprintf('/integrations/%s/actions/%s', $integration->getId(), RemoteInboxIntegration::ACTION_RETRY_FAILED), self::OWNER, []);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['taken' => 1, 'retried' => 1], $response->toArray());
        $this->assertRemoteFiles(['in/a.png', 'in/a.png.sha256']);

        $this->consumeImportMessages();
        $this->assertSame(1, $this->findInboxImport($integration)->getCreated());
    }

    public function testTheFieldsOfTheSidecarsWinOverThoseOfTheManifestAndOfThePath(): void
    {
        $integration = $this->createInbox([
            'pathPatterns' => ['^(?<brand>[^/]+)/(?<sku>[A-Z0-9]+)_'],
            'collectionPath' => 'Brands/{brand}',
            'keyTemplate' => '{brand}-{sku}',
            'mapping' => [['field' => 'sku', 'target' => 'externalId']],
        ]);
        $this->deliver('in/acme/manifest.json', '{"assets": [{"file": "AB12_front.png", "sku": "FROM-MANIFEST"}, {"file": "CD34_front.png"}]}');
        $this->deliver('in/acme/AB12_front.png', self::png());
        $this->deliver('in/acme/AB12_front.png.json', '{"sku": "FROM-JSON"}');
        $this->deliver('in/acme/AB12_front.png.xml', '<asset><sku>FROM-XML</sku></asset>');
        $this->deliver('in/acme/CD34_front.png', self::png());

        $this->assertSame(2, $this->poll($integration)['taken']);
        $this->consumeImportMessages();

        $this->assertSame('FROM-XML', $this->findInboxAsset('acme-FROM-XML')->getExternalId());
        $asset = $this->findInboxAsset('acme-CD34');
        $this->assertSame('CD34', $asset->getExternalId());
        $this->assertSame('acme', $asset->getReferenceCollection()?->getName());
        $this->assertSame('Brands', $asset->getReferenceCollection()->getParent()?->getName());
    }

    public function testDeletedOnSuccessKeptOnFailure(): void
    {
        $integration = $this->createInbox([
            'onSuccess' => 'delete',
            'onFailure' => 'keep',
            'checksum' => ['required' => true],
        ]);
        $this->deliver('in/a.png', self::png());
        $this->deliver('in/a.png.md5', md5(self::png()));
        $this->deliver('in/b.png', self::png());

        $this->assertSame(2, $this->poll($integration)['taken']);
        $this->consumeImportMessages();

        $this->assertRemoteFiles(['in/b.png']);
        $this->assertSame(['in/b.png' => RemoteInboxFile::STATUS_FAILED], $this->getTrackedFiles($integration));
        // Kept in place, unchanged: not taken again
        $this->assertSame(0, $this->poll($integration)['taken']);
    }

    public function testAFileWhoseSidecarCannotBeReadIsRefusedAlone(): void
    {
        $integration = $this->createInbox();
        $this->deliver('in/a.png', self::png());
        $this->deliver('in/a.png.json', '{"externalId": "EXT-A"}');
        chmod($this->remoteDir.'/in/a.png.json', 0o000);
        $this->deliver('in/b.png', self::png());

        $this->assertSame(1, $this->poll($integration)['taken']);

        $failed = 'failed/'.date('Y-m-d').'/';
        $this->assertRemoteFiles(['in/b.png', $failed.'a.png', $failed.'a.png.error.txt', $failed.'a.png.json']);
        $this->assertStringContainsString('a.png.json', $this->readRemote($failed.'a.png.error.txt'));
    }

    public function testTheSidecarsOfAManifestFollowIt(): void
    {
        $integration = $this->createInbox();
        $manifest = '{"file": "a.png"}';
        $this->deliver('in/manifest.ndjson', $manifest);
        $this->deliver('in/manifest.ndjson.sha256', hash('sha256', $manifest));
        $this->deliver('in/a.png', self::png());

        $this->assertSame(1, $this->poll($integration)['taken']);
        $this->consumeImportMessages();
        self::getService(FinalizeRemoteInboxImportHandler::class)(new FinalizeRemoteInboxImport($this->findInboxImport($integration)->getId()));

        $processed = 'processed/'.date('Y-m-d').'/';
        $this->assertRemoteFiles([
            $processed.'a.png',
            $processed.'manifest.ndjson',
            $processed.'manifest.ndjson.sha256',
        ]);
        $this->assertSame(0, $this->poll($integration)['taken']);
    }

    public function testTheSidecarsAreReadWhateverTheCaseOfTheirExtension(): void
    {
        $integration = $this->createInbox(['checksum' => ['required' => true]]);
        $this->deliver('in/a.png', self::png());
        $this->deliver('in/a.png.SHA256', hash('sha256', self::png()));
        $this->deliver('in/a.png.Json', '{"externalId": "EXT-A"}');

        $this->assertSame(1, $this->poll($integration)['taken']);
        $this->consumeImportMessages();

        $asset = $this->findInboxAsset('a.png');
        $this->assertSame('EXT-A', $asset->getExternalId());
        $this->assertSame('sha256:'.hash('sha256', self::png()), $asset->getSource()->getExpectedChecksum());
    }

    public function testATransferCutByTheServerIsRetriedByMessenger(): void
    {
        $integration = $this->createInbox(['datedSubfolders' => false]);
        $this->deliver('in/a.png', self::png());
        $this->assertSame(1, $this->poll($integration)['taken']);
        $this->consumeImportMessages(DispatchAssetImport::class);
        $entries = $this->getQueuedMessagesOfClass($this->bulkQueue, ImportAssetEntry::class);
        $this->assertCount(1, $entries);

        // The server becomes unreachable
        $this->setSource($integration, ['host' => 'supplier.invalid']);
        $handler = self::getService(ImportAssetEntryHandler::class);
        try {
            $handler($entries[0], retryCount: 2);
            $this->fail('The transfer should be retried');
        } catch (\Throwable $e) {
            $this->assertTrue(RemoteInboxConnector::isTransient($e), $e->getMessage());
        }
        $this->assertSame(0, $this->findInboxImport($integration)->getFailed());

        // Last attempt: the entry fails, the file stays in place
        $handler($entries[0], retryCount: 3);
        $import = $this->findInboxImport($integration);
        $this->assertSame(1, $import->getFailed());
        $this->assertSame(AssetImportStatusEnum::Completed, $import->getStatus());
        $errors = $this->apiRequest('GET', '/asset-imports/'.$import->getId().'/errors', self::OWNER)->toArray();
        $this->assertStringStartsWith('Remote server unavailable', $errors['member'][0]['message']);
        $this->assertRemoteFiles(['in/a.png']);
        $this->assertSame(['in/a.png' => RemoteInboxFile::STATUS_FAILED], $this->getTrackedFiles($integration));

        // Back: the failed file is retried
        $this->setSource($integration, ['host' => 'supplier'.LocalRemoteFilesystemFactory::LOCAL_HOST_SUFFIX]);
        $this->assertSame(['taken' => 1, 'retried' => 1], $this->poll($integration, retryFailed: true));
        $this->consumeImportMessages();
        $this->assertRemoteFiles(['processed/a.png']);
    }

    public function testTheFilesOfAnImportWhichNeverEndedAreTakenAgain(): void
    {
        $integration = $this->createInbox();
        $this->deliver('in/a.png', self::png());
        $this->assertSame(1, $this->poll($integration)['taken']);
        // The import is never dispatched
        $this->assertSame(0, $this->poll($integration)['taken']);

        for ($attempt = 1; $attempt <= RemoteInboxPoller::MAX_ATTEMPTS; ++$attempt) {
            $this->assertSame(1, $this->poll($integration, now: '+25 hours')['taken'], 'Attempt '.$attempt);
        }

        $this->assertSame(0, $this->poll($integration, now: '+25 hours')['taken']);
        $failed = 'failed/'.date('Y-m-d', strtotime('+25 hours')).'/';
        $this->assertRemoteFiles([$failed.'a.png', $failed.'a.png.error.txt']);
        $this->assertStringContainsString('Not imported after 3 attempts', $this->readRemote($failed.'a.png.error.txt'));
    }

    public function testAnUnreachableServerIsNotifiedToTheIntegration(): void
    {
        $integration = $this->createInbox(['source' => [
            'protocol' => 'sftp',
            'sftp' => ['host' => 'supplier.invalid', 'username' => 'supplier', 'password' => 'test-password'],
        ]]);

        self::getService(PollRemoteInboxHandler::class)(new PollRemoteInbox($integration->getId()));

        self::getEntityManager()->clear();
        $errors = self::getEntityManager()->find(WorkspaceIntegration::class, $integration->getId())->getLastErrors();
        $this->assertCount(1, $errors);
        $this->assertStringStartsWith('Remote server unavailable', $errors[0]['message']);
    }

    public function testTheConfigurationIsValidated(): void
    {
        $post = fn (array $config): array => $this->apiRequest('POST', '/integrations', self::OWNER, [
            'integration' => RemoteInboxIntegration::NAME,
            'workspace' => '/workspaces/'.$this->workspace->getId(),
            'public' => false,
            'config' => $config + ['source' => self::source($this->remoteDir)],
        ])->toArray(false);

        $source = self::source($this->remoteDir);
        unset($source['sftp']['username']);
        $this->assertSame(['config.source.sftp.username'], array_column($post(['source' => $source])['violations'] ?? [], 'propertyPath'));
        $this->assertSame(['config.processedDir'], array_column($post(['incomingDir' => 'in', 'processedDir' => 'in'])['violations'] ?? [], 'propertyPath'));
        $this->assertSame(['config.failedDir'], array_column($post(['incomingDir' => 'in', 'failedDir' => ''])['violations'] ?? [], 'propertyPath'));
        $this->assertSame(['config.pathPatterns.0'], array_column($post(['pathPatterns' => ['(unclosed']])['violations'] ?? [], 'propertyPath'));
        $this->assertSame(['config.mapping.0.target'], array_column($post(['mapping' => [['field' => 'a', 'target' => 'unknown']]])['violations'] ?? [], 'propertyPath'));

        $data = $post(['incomingDir' => 'in', 'processedDir' => 'in/done', 'onFailure' => 'keep', 'failedDir' => '']);
        $this->assertResponseStatusCodeSame(201);
        $this->assertArrayHasKey('id', $data);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function createInbox(array $config = []): WorkspaceIntegration
    {
        $em = self::getEntityManager();
        $integration = new WorkspaceIntegration();
        $integration->setWorkspace($em->find(Workspace::class, $this->workspace->getId()));
        $integration->setOwnerId(KeycloakClientTestMock::USER_UID);
        $integration->setPublic(false);
        $integration->setIntegration(RemoteInboxIntegration::NAME);
        if (isset($config['name'])) {
            $integration->setName($config['name']);
            unset($config['name']);
        }
        $integration->setConfig($config + [
            'source' => self::source($this->remoteDir),
            'incomingDir' => 'in',
        ]);
        $em->persist($integration);
        $em->flush();

        return $integration;
    }

    /**
     * @return array<string, mixed>
     */
    private static function source(string $dir): array
    {
        return [
            'protocol' => 'sftp',
            'sftp' => [
                'host' => 'supplier'.LocalRemoteFilesystemFactory::LOCAL_HOST_SUFFIX,
                'username' => 'supplier',
                'password' => 'test-password',
                'root' => $dir,
            ],
        ];
    }

    /**
     * @param array<string, mixed> $sftp
     */
    private function setSource(WorkspaceIntegration $integration, array $sftp): void
    {
        $em = self::getEntityManager();
        $em->clear();
        $integration = $em->find(WorkspaceIntegration::class, $integration->getId());
        $config = $integration->getConfig();
        $config['source']['sftp'] = $sftp + $config['source']['sftp'];
        $integration->setConfig($config);
        $em->flush();
    }

    /**
     * @return array{taken: int, retried: int, busy?: bool}
     */
    private function poll(WorkspaceIntegration $integration, string $now = 'now', bool $retryFailed = false): array
    {
        self::getEntityManager()->clear();
        $config = self::getService(IntegrationManager::class)->getIntegrationConfiguration(
            self::getEntityManager()->find(WorkspaceIntegration::class, $integration->getId())
        );

        $result = self::getService(RemoteInboxPoller::class)->run($config, $retryFailed, new \DateTimeImmutable($now));
        self::getEntityManager()->clear();

        return $result;
    }

    /**
     * @param int $age seconds since its last modification
     */
    private function deliver(string $path, string $content, int $age = 3600): void
    {
        $file = $this->remoteDir.'/'.$path;
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0o777, true);
        }
        file_put_contents($file, $content);
        touch($file, time() - $age);
    }

    private function readRemote(string $path): string
    {
        return (string) file_get_contents($this->remoteDir.'/'.$path);
    }

    private function remoteExists(string $path): bool
    {
        return is_file($this->remoteDir.'/'.$path);
    }

    /**
     * @param list<string> $expected
     */
    private function assertRemoteFiles(array $expected): void
    {
        $files = [];
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($this->remoteDir, \FilesystemIterator::SKIP_DOTS));
        foreach ($iterator as $file) {
            $files[] = substr($file->getPathname(), strlen($this->remoteDir) + 1);
        }
        sort($files);
        sort($expected);

        $this->assertSame($expected, $files);
    }

    /**
     * @return array<string, string> the status by path
     */
    private function getTrackedFiles(WorkspaceIntegration $integration): array
    {
        self::getEntityManager()->clear();
        $tracked = [];
        foreach (self::getEntityManager()->getRepository(RemoteInboxFile::class)->findBy(['integration' => $integration->getId()]) as $row) {
            $tracked[$row->getPath()] = $row->getStatus();
        }
        ksort($tracked);

        return $tracked;
    }

    private function findInboxImport(WorkspaceIntegration $integration): AssetImport
    {
        self::getEntityManager()->clear();

        return self::getEntityManager()->getRepository(AssetImport::class)->findOneBy(['integration' => $integration->getId()]);
    }

    private function findInboxAsset(string $key): Asset
    {
        self::getEntityManager()->clear();
        $asset = self::getEntityManager()->getRepository(Asset::class)->findOneBy(['workspace' => $this->workspace->getId(), 'key' => $key]);
        $this->assertInstanceOf(Asset::class, $asset, sprintf('Asset "%s" not found', $key));

        return $asset;
    }

    private static function png(): string
    {
        return (string) base64_decode(self::PNG, true);
    }
}
