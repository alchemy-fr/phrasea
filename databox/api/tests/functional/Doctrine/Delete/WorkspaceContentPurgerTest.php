<?php

declare(strict_types=1);

namespace App\Tests\Functional\Doctrine\Delete;

use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\ESBundle\Indexer\SearchIndexer;
use Alchemy\WebhookBundle\Config\EntityRegistry;
use Alchemy\WebhookBundle\Consumer\WebhookEvent;
use Alchemy\WebhookBundle\Doctrine\Listener\EntityListener;
use Alchemy\WebhookBundle\Entity\Webhook;
use Alchemy\WebhookBundle\Webhook\WebhookTrigger;
use App\Consumer\Handler\File\DeleteFileFromStorage;
use App\Consumer\Handler\File\DeleteFilesIfOrphan;
use App\Consumer\Handler\File\ReevaluateFileAnalyses;
use App\Consumer\WorkerQueue;
use App\Doctrine\Delete\WorkspaceContentPurger;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetAttachment;
use App\Entity\Core\AssetFileVersion;
use App\Entity\Core\AssetRendition;
use App\Entity\Core\Collection;
use App\Entity\Core\File;
use App\Entity\Core\FileDuplicate;
use App\Entity\Core\Workspace;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\InterceptedTransports;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * The SQL purge of a workspace does what the Doctrine listeners do for entities removed one by
 * one: nothing is left of the workspace, nothing else is touched, and the storage is told.
 */
final class WorkspaceContentPurgerTest extends AbstractDataboxTestCase
{
    private const string USER = KeycloakClientTestMock::USER_UID;
    private const array TRANSPORTS = [WorkerQueue::P1, WorkerQueue::P2, WorkerQueue::HEAVY, WorkerQueue::BULK];

    public function testPurgesAssetsWithWhatIsAttachedToThemBatchAfterBatch(): void
    {
        $em = self::getEntityManager();
        $workspace = $this->createWorkspace();
        $other = $this->createWorkspace(['slug' => 'kept', 'name' => 'Kept']);
        $collection = $this->createCollection(['workspace' => $workspace]);
        $definition = $this->createAttributeDefinition(['workspace' => $workspace, 'name' => 'Description']);

        $assets = [];
        $paths = [];
        for ($i = 0; $i < 5; ++$i) {
            $asset = $this->createAsset([
                'workspace' => $workspace,
                'collectionId' => $collection->getId(),
                'attributes' => [['definition' => $definition, 'value' => 'Value '.$i]],
                'no_flush' => true,
            ]);
            $asset->setSource($this->createFile($workspace, $paths[] = sprintf('purged/%d/source.jpg', $i), ['Exif' => ['Make' => ['Acme']]]));
            $this->createRendition($asset, 'preview', $this->createFile($workspace, $paths[] = sprintf('purged/%d/preview.jpg', $i)));
            $assets[] = $asset;
        }
        $version = new AssetFileVersion();
        $version->setAsset($assets[0]);
        $version->setFile($this->createFile($workspace, $paths[] = 'purged/0/version.jpg'));
        $em->persist($version);

        $kept = $this->createAsset(['workspace' => $other, 'no_flush' => true]);
        $kept->setSource($this->createFile($other, 'kept/source.jpg', ['Exif' => ['Make' => ['Acme']]]));
        $this->createRendition($kept, 'preview', $this->createFile($other, 'kept/preview.jpg'));
        $em->flush();

        // Attachments between the assets of the first and of the last batch, in both directions
        usort($assets, static fn (Asset $a, Asset $b): int => strcmp($a->getId(), $b->getId()));
        foreach ([[$assets[0], $assets[4]], [$assets[4], $assets[0]]] as [$asset, $attached]) {
            $attachment = new AssetAttachment();
            $attachment->setAsset($asset);
            $attachment->setAttachment($attached);
            $em->persist($attachment);
        }
        $em->flush();
        foreach ([...$assets, $kept] as $asset) {
            $this->grantUserOnObject(self::USER, $asset, PermissionInterface::VIEW);
        }
        $em->flush();

        $workspaceId = $workspace->getId();
        $otherId = $other->getId();
        $keptId = $kept->getId();
        $em->clear();
        $transports = InterceptedTransports::intercept(self::getContainer(), ...self::TRANSPORTS);

        $this->assertSame(5, $this->createPurger(assetBatchSize: 2)->purgeAssets($workspaceId));

        $this->assertSame(0, $this->countRows('asset', ['workspace_id' => $workspaceId]));
        $this->assertSame(0, $this->countRows('file', ['workspace_id' => $workspaceId]));
        foreach ([
            'asset' => 1,
            'attribute' => 0,
            'asset_rendition' => 1,
            'asset_file_version' => 0,
            'asset_attachment' => 0,
            'collection_asset' => 0,
            'file' => 2,
            'file_metadata' => 1,
        ] as $table => $expected) {
            $this->assertSame($expected, $this->countRows($table), $table);
        }
        $this->assertSame([$keptId], $em->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT object_id FROM access_control_entry WHERE object_type = :type',
            ['type' => Asset::OBJECT_TYPE],
        ));
        $this->assertNotNull($em->find(Collection::class, $collection->getId()));
        $this->assertSame(1, $this->countRows('asset', ['workspace_id' => $otherId]));

        // Every object of the storage is deleted once, off the transport of the interactive deletions
        $sent = $this->getSentTo($transports, DeleteFileFromStorage::class);
        $this->assertNotEmpty($sent);
        foreach ($sent as $envelope) {
            $this->assertSame([WorkerQueue::BULK], $envelope->last(TransportNamesStamp::class)?->getTransportNames());
        }
        sort($paths);
        $this->assertSame($paths, $this->getDeletedPaths($transports));
        $this->assertSame([], $this->getSentTo($transports, DeleteFilesIfOrphan::class));
        $this->assertSame([], $this->getSentTo($transports, WebhookEvent::class));
    }

    public function testAFileSharedByTwoAssetsGoesWithTheLastOne(): void
    {
        $em = self::getEntityManager();
        $workspace = $this->createWorkspace();
        $file = $this->createFile($workspace, 'shared/source.jpg');
        foreach (['First', 'Second'] as $name) {
            $asset = $this->createAsset(['workspace' => $workspace, 'name' => $name, 'no_flush' => true]);
            $asset->setSource($file);
        }
        $em->flush();
        $workspaceId = $workspace->getId();
        $em->clear();
        $transports = InterceptedTransports::intercept(self::getContainer(), ...self::TRANSPORTS);

        $this->assertSame(2, $this->createPurger(assetBatchSize: 1)->purgeAssets($workspaceId));

        $this->assertSame(0, $this->countRows('file'));
        $sent = $this->getSentTo($transports, DeleteFileFromStorage::class);
        $this->assertCount(1, $sent);
        $this->assertSame(['shared/source.jpg'], $sent[0]->getMessage()->getPaths());
    }

    public function testTheFilesOfAnotherWorkspaceAreOnlyCheckedForOrphans(): void
    {
        $em = self::getEntityManager();
        $workspace = $this->createWorkspace();
        $other = $this->createWorkspace(['slug' => 'kept', 'name' => 'Kept']);
        $foreignFile = $this->createFile($other, 'kept/source.jpg');
        // The analysis of a file of another workspace holds a purged file as a duplicate
        $owner = $this->createFile($other, 'kept/owner.jpg');
        $duplicate = $this->createFile($workspace, 'purged/duplicate.jpg');
        $link = new FileDuplicate();
        $link->setFile($owner);
        $link->setDuplicateFile($duplicate);
        $link->setAnalyzer('checksum');
        $em->persist($link);

        $asset = $this->createAsset(['workspace' => $workspace, 'no_flush' => true]);
        $asset->setSource($foreignFile);
        $this->createRendition($asset, 'preview', $duplicate);
        $em->flush();
        $workspaceId = $workspace->getId();
        $foreignFileId = $foreignFile->getId();
        $ownerId = $owner->getId();
        $em->clear();
        $transports = InterceptedTransports::intercept(self::getContainer(), ...self::TRANSPORTS);

        $this->assertSame(1, $this->createPurger()->purgeAssets($workspaceId));

        $this->assertNotNull($em->find(File::class, $foreignFileId));
        $this->assertNotNull($em->find(File::class, $ownerId));
        $this->assertSame(0, $this->countRows('file', ['workspace_id' => $workspaceId]));
        $this->assertSame(0, $this->countRows('file_duplicate'));

        $orphanChecks = $this->getSentTo($transports, DeleteFilesIfOrphan::class);
        $this->assertCount(1, $orphanChecks);
        $this->assertSame([$foreignFileId], $orphanChecks[0]->getMessage()->getIds());
        $reevaluations = $this->getSentTo($transports, ReevaluateFileAnalyses::class);
        $this->assertCount(1, $reevaluations);
        $this->assertSame([$ownerId], $reevaluations[0]->getMessage()->getFileIds());
        $deletions = $this->getSentTo($transports, DeleteFileFromStorage::class);
        $this->assertCount(1, $deletions);
        $this->assertSame(['purged/duplicate.jpg'], $deletions[0]->getMessage()->getPaths());
    }

    public function testPurgesTheFilesNoAssetHolds(): void
    {
        $em = self::getEntityManager();
        $workspace = $this->createWorkspace();
        $other = $this->createWorkspace(['slug' => 'kept', 'name' => 'Kept']);
        $paths = [];
        for ($i = 0; $i < 5; ++$i) {
            $this->createFile($workspace, $paths[] = sprintf('purged/%d.jpg', $i), ['Exif' => ['Make' => ['Acme']]]);
        }
        $remote = $this->createFile($workspace, 'https://example.com/remote.jpg');
        $remote->setStorage(File::STORAGE_URL);
        $this->createFile($other, 'kept/file.jpg');
        // Still the source of an asset: left to the purge of the assets
        $asset = $this->createAsset(['workspace' => $workspace, 'no_flush' => true]);
        $asset->setSource($this->createFile($workspace, 'held/source.jpg'));
        $em->flush();
        $workspaceId = $workspace->getId();
        $em->clear();
        $transports = InterceptedTransports::intercept(self::getContainer(), ...self::TRANSPORTS);

        $this->assertSame(6, $this->createPurger(fileBatchSize: 2)->purgeFiles($workspaceId));

        $this->assertSame(['held/source.jpg'], $em->getConnection()->fetchFirstColumn(
            'SELECT path FROM file WHERE workspace_id = :ws',
            ['ws' => $workspaceId],
        ));
        $this->assertSame(1, $this->countRows('file', ['workspace_id' => $other->getId()]));
        $this->assertSame(0, $this->countRows('file_metadata'));

        $this->assertSame($paths, $this->getDeletedPaths($transports));
    }

    public function testPurgesTheCollectionsOfTheWorkspace(): void
    {
        $em = self::getEntityManager();
        $workspace = $this->createWorkspace();
        $other = $this->createWorkspace(['slug' => 'kept', 'name' => 'Kept']);
        $parent = $this->createCollection(['workspace' => $workspace, 'name' => 'Parent']);
        $child = $this->createCollection(['workspace' => $workspace, 'name' => 'Child', 'parent' => $parent]);
        $grandChild = $this->createCollection(['workspace' => $workspace, 'name' => 'Grand child', 'parent' => $child]);
        $kept = $this->createCollection(['workspace' => $other, 'name' => 'Kept']);
        foreach ([$parent, $grandChild, $kept] as $collection) {
            $this->grantUserOnObject(self::USER, $collection, PermissionInterface::VIEW);
        }
        $em->flush();
        $workspaceId = $workspace->getId();
        $keptId = $kept->getId();
        $em->clear();
        $transports = InterceptedTransports::intercept(self::getContainer(), ...self::TRANSPORTS);

        $this->assertSame(3, $this->createPurger()->purgeCollections($workspaceId));

        $this->assertSame([$keptId], $em->getConnection()->fetchFirstColumn('SELECT id FROM collection'));
        $this->assertSame([$keptId], $em->getConnection()->fetchFirstColumn(
            'SELECT DISTINCT object_id FROM access_control_entry WHERE object_type = :type',
            ['type' => Collection::OBJECT_TYPE],
        ));
        $this->assertSame([], $this->getSentTo($transports, WebhookEvent::class));
    }

    public function testTellsTheWebhooksListeningToTheDeletions(): void
    {
        $em = self::getEntityManager();
        // The listener reads the webhooks once, on the first flush it sees
        EntityListener::$enabled = false;
        try {
            $webhook = new Webhook();
            $webhook->setUrl('https://webhook.test/hook');
            $webhook->setEvents(['asset:delete', 'collection:delete']);
            $em->persist($webhook);
            $em->flush();
        } finally {
            EntityListener::$enabled = true;
        }

        $workspace = $this->createWorkspace();
        $collection = $this->createCollection(['workspace' => $workspace]);
        $assetIds = [];
        for ($i = 0; $i < 3; ++$i) {
            $assetIds[] = $this->createAsset(['workspace' => $workspace])->getId();
        }
        $em->flush();
        $workspaceId = $workspace->getId();
        $collectionId = $collection->getId();
        $em->clear();
        $transports = InterceptedTransports::intercept(self::getContainer(), ...self::TRANSPORTS);

        $purger = $this->createPurger(assetBatchSize: 2);
        $purger->purgeAssets($workspaceId);
        $purger->purgeCollections($workspaceId);

        $events = [];
        foreach ($this->getSentTo($transports, WebhookEvent::class) as $envelope) {
            $events[$envelope->getMessage()->getEvent()][] = $envelope->getMessage()->getPayload()['id'];
        }
        sort($assetIds);
        sort($events['asset:delete']);
        $this->assertSame(['asset:delete' => $assetIds, 'collection:delete' => [$collectionId]], $events);
    }

    public function testAMessageTheTransportRefusesIsSentAgain(): void
    {
        $em = self::getEntityManager();
        $workspace = $this->createWorkspace();
        $asset = $this->createAsset(['workspace' => $workspace, 'no_flush' => true]);
        $asset->setSource($this->createFile($workspace, 'purged/source.jpg'));
        $em->flush();
        $workspaceId = $workspace->getId();
        $em->clear();

        $dispatched = [];
        $clock = new MockClock();
        $start = $clock->now();
        $purger = $this->createPurger(bus: $this->createFailingBus(3, $dispatched), clock: $clock);

        $this->assertSame(1, $purger->purgeAssets($workspaceId));

        $this->assertCount(1, $dispatched);
        $this->assertInstanceOf(DeleteFileFromStorage::class, $dispatched[0]);
        $this->assertSame(['purged/source.jpg'], $dispatched[0]->getPaths());
        // Waited 1, 2 then 4 seconds
        $this->assertSame(7, $clock->now()->getTimestamp() - $start->getTimestamp());
    }

    public function testGivesUpOnATransportThatStaysDown(): void
    {
        $em = self::getEntityManager();
        $workspace = $this->createWorkspace();
        $asset = $this->createAsset(['workspace' => $workspace, 'no_flush' => true]);
        $asset->setSource($this->createFile($workspace, 'purged/source.jpg'));
        $em->flush();
        $workspaceId = $workspace->getId();
        $em->clear();

        $dispatched = [];
        $purger = $this->createPurger(bus: $this->createFailingBus(PHP_INT_MAX, $dispatched));

        try {
            $purger->purgeAssets($workspaceId);
            $this->fail('The transport failure must stop the purge.');
        } catch (TransportException) {
        }

        $this->assertSame([], $dispatched);
        // The batch was committed before its messages were sent: the next run goes on from there
        $this->assertSame(0, $this->countRows('asset', ['workspace_id' => $workspaceId]));
    }

    public function testRefusesToRunWithinATransaction(): void
    {
        $em = self::getEntityManager();
        $workspace = $this->createWorkspace();
        $this->createAsset(['workspace' => $workspace]);
        $purger = $this->createPurger();

        $em->beginTransaction();
        try {
            $this->expectException(\LogicException::class);
            $purger->purgeAssets($workspace->getId());
        } finally {
            $em->rollback();
        }
    }

    private function createPurger(
        int $assetBatchSize = WorkspaceContentPurger::ASSET_BATCH_SIZE,
        int $fileBatchSize = WorkspaceContentPurger::FILE_BATCH_SIZE,
        ?MessageBusInterface $bus = null,
        ?MockClock $clock = null,
    ): WorkspaceContentPurger {
        return new WorkspaceContentPurger(
            self::getEntityManager(),
            $bus ?? self::getService(MessageBusInterface::class),
            self::getService(SearchIndexer::class),
            self::getService(EntityRegistry::class),
            self::getService(WebhookTrigger::class),
            $clock ?? new MockClock(),
            new NullLogger(),
            $assetBatchSize,
            $fileBatchSize,
        );
    }

    /**
     * A bus whose transport fails a number of times before it takes the messages.
     *
     * @param list<object> $dispatched filled with the messages that left
     */
    private function createFailingBus(int $failures, array &$dispatched): MessageBusInterface
    {
        return new class($failures, $dispatched) implements MessageBusInterface {
            /**
             * @param list<object> $dispatched
             */
            public function __construct(private int $failures, private array &$dispatched)
            {
            }

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                if ($this->failures-- > 0) {
                    throw new TransportException('Wait timeout exceed');
                }
                $envelope = Envelope::wrap($message, $stamps);
                $this->dispatched[] = $envelope->getMessage();

                return $envelope;
            }
        };
    }

    /**
     * @param array<string, array<string, list<mixed>>>|null $metadata
     */
    private function createFile(Workspace $workspace, string $path, ?array $metadata = null): File
    {
        $file = new File();
        $file->setWorkspace($workspace);
        $file->setStorage(File::STORAGE_S3_MAIN);
        $file->setPath($path);
        $file->setType('image/jpeg');
        $file->setMetadata($metadata);
        self::getEntityManager()->persist($file);

        return $file;
    }

    private function createRendition(Asset $asset, string $name, File $file): AssetRendition
    {
        $rendition = new AssetRendition();
        $rendition->setAsset($asset);
        $rendition->setName($name);
        $rendition->setFile($file);
        self::getEntityManager()->persist($rendition);

        return $rendition;
    }

    /**
     * @param array<string, string> $criteria
     */
    private function countRows(string $table, array $criteria = []): int
    {
        $query = self::getEntityManager()->getConnection()->createQueryBuilder()
            ->select('COUNT(*)')
            ->from($table);
        foreach ($criteria as $column => $value) {
            $query->andWhere(sprintf('%1$s = :%1$s', $column))->setParameter($column, $value);
        }

        return (int) $query->executeQuery()->fetchOne();
    }

    /**
     * @return list<string> the paths the storage was asked to delete, sorted
     */
    private function getDeletedPaths(InterceptedTransports $transports): array
    {
        $paths = [];
        foreach ($this->getSentTo($transports, DeleteFileFromStorage::class) as $envelope) {
            $message = $envelope->getMessage();
            \assert($message instanceof DeleteFileFromStorage);
            $paths = [...$paths, ...$message->getPaths()];
        }
        sort($paths);

        return $paths;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $messageClass
     *
     * @return list<Envelope>
     */
    private function getSentTo(InterceptedTransports $transports, string $messageClass): array
    {
        return array_values(array_filter(
            $transports->getSent(),
            static fn (Envelope $envelope): bool => $envelope->getMessage() instanceof $messageClass,
        ));
    }
}
