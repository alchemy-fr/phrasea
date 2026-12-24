<?php

declare(strict_types=1);

namespace App\Tests\Functional\Search;

use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\ESBundle\Indexer\Operation;
use Alchemy\ESBundle\Indexer\SearchIndexer;
use Alchemy\ESBundle\Message\ESIndex;
use App\Consumer\Handler\Asset\AssetsDelete;
use App\Consumer\Handler\Asset\AssetsDeleteHandler;
use App\Entity\Core\Asset;
use App\Service\Asset\AssetDeletionScheduler;
use App\Tests\Functional\AbstractSearchTestCase;
use App\Tests\Functional\Api\Asset\AssetApiTestTrait;
use App\Tests\Functional\InterceptedTransports;
use Doctrine\ORM\Event\OnFlushEventArgs;
use Doctrine\ORM\Events;
use Elastica\Query;
use PHPUnit\Framework\Attributes\DataProvider;
use Ramsey\Uuid\Uuid;

/**
 * The deleted assets leave the searches with the response of the API, even though the workers
 * are busy (messages kept in the p2 transport). The index goes back to the database on failure.
 */
final class AssetDeletionVisibilityTest extends AbstractSearchTestCase
{
    use AssetApiTestTrait;

    private const string FAILURE = 'Database failure';

    public function testPermanentlyDeletedAssetsLeaveTheTrashAtOnce(): void
    {
        $ids = $this->createIndexedAssets(2, trashed: true);
        [$deletedId, $keptId] = $ids;
        $this->assertSame([$deletedId => true, $keptId => true], $this->getIndexedDeletedFlags($ids));
        $queue = InterceptedTransports::intercept(self::getContainer(), 'p2');

        $this->request('POST', '/assets/delete-multiple', self::OWNER, ['ids' => [$deletedId], 'hardDelete' => true]);

        $this->assertResponseStatusCodeSame(204);
        $messages = self::getDeletions($queue);
        $this->assertCount(1, $messages);
        $this->assertSame([$deletedId], $messages[0]->getIds());
        $this->assertTrue($messages[0]->isHardDelete());
        $this->assertSame([$keptId], $this->searchIds(['conditions' => ['@deleted = true']]));
        $this->assertNotNull($this->reloadAsset($deletedId), 'The database is purged by the worker');
    }

    public function testDeletingASingleAssetLeavesTheSearchAtOnce(): void
    {
        [$deletedId, $keptId] = $this->createIndexedAssets(2);
        $queue = InterceptedTransports::intercept(self::getContainer(), 'p2');

        $this->request('DELETE', '/assets/'.$deletedId, self::OWNER);

        $this->assertResponseStatusCodeSame(204);
        $this->assertCount(1, self::getDeletions($queue));
        $this->assertSame([$keptId], $this->searchIds());
    }

    public function testTrashedAssetsLeaveTheSearchAtOnce(): void
    {
        [$trashedId, $keptId] = $this->createIndexedAssets(2);
        $queue = InterceptedTransports::intercept(self::getContainer(), 'p2');

        $this->request('POST', '/assets/delete-multiple', self::OWNER, ['ids' => [$trashedId]]);

        $this->assertResponseStatusCodeSame(204);
        $messages = self::getDeletions($queue);
        $this->assertCount(1, $messages);
        $this->assertFalse($messages[0]->isHardDelete());
        $this->assertSame([$keptId], $this->searchIds());
        $this->assertSame([$trashedId], $this->searchIds(['conditions' => ['@deleted = true']]));
        $this->assertNull($this->reloadAsset($trashedId)->getDeletedAt(), 'The database is updated by the worker');
    }

    public function testAssetsTrashedByKeysLeaveTheSearchAtOnce(): void
    {
        [$trashedId, $keptId] = $this->createIndexedAssets(2);
        $trashed = $this->reloadAsset($trashedId);
        $trashed->setKey('trashed-key');
        self::getEntityManager()->flush();
        // Indexed now: left pending, this change would be indexed when the request below
        // terminates, from the database where the asset is not trashed yet
        $this->indexAssets();
        $workspaceId = $trashed->getWorkspaceId();
        $queue = InterceptedTransports::intercept(self::getContainer(), 'p2');

        $this->request('DELETE', '/assets-by-keys', self::OWNER, [
            'workspaceId' => $workspaceId,
            'keys' => ['trashed-key'],
        ]);

        $this->assertResponseStatusCodeSame(204);
        $messages = self::getDeletions($queue);
        $this->assertCount(1, $messages);
        $this->assertSame([$trashedId], $messages[0]->getIds());
        $this->assertFalse($messages[0]->isHardDelete());
        $this->assertSame([$keptId], $this->searchIds());
        $this->assertNull($this->reloadAsset($trashedId)->getDeletedAt(), 'The database is updated by the worker');
    }

    public function testTheDatabaseIsPurgedByIndependentBatches(): void
    {
        $ids = $this->createIndexedAssets(120);
        $queue = InterceptedTransports::intercept(self::getContainer(), 'p2');

        // An asset sent twice is deleted once
        $this->request('POST', '/assets/delete-multiple', self::OWNER, ['ids' => [...$ids, $ids[0]]]);

        $this->assertResponseStatusCodeSame(204);
        $batches = array_map(static fn (AssetsDelete $message): array => $message->getIds(), self::getDeletions($queue));
        $this->assertSame([50, 50, 20], array_map(count(...), $batches));
        $this->assertSame($ids, array_merge(...$batches));
    }

    public function testADeniedDeletionLeavesTheIndexAndTheDatabaseUntouched(): void
    {
        $workspace = $this->createOwnedWorkspace();
        $this->grantUserOnObject(self::OTHER, $workspace, PermissionInterface::VIEW | PermissionInterface::CHILD_CREATE);
        $mine = $this->createAsset(['ownerId' => self::OTHER])->getId();
        $notMine = $this->createAsset(['ownerId' => self::OWNER])->getId();
        $this->indexAssets();
        $queue = InterceptedTransports::intercept(self::getContainer(), 'p2');

        $this->request('POST', '/assets/delete-multiple', self::OTHER, ['ids' => [$mine, $notMine], 'hardDelete' => true]);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame([], self::getDeletions($queue));
        $this->assertSame([$mine => false, $notMine => false], $this->getIndexedDeletedFlags([$mine, $notMine]));
        $this->assertNotNull($this->reloadAsset($mine));
        $this->assertNotNull($this->reloadAsset($notMine));
    }

    #[DataProvider('hardDeleteProvider')]
    public function testTheAssetsOfAFailedBatchAreVisibleAgain(bool $hardDelete): void
    {
        [$id] = $this->createIndexedAssets(1, trashed: $hardDelete);
        InterceptedTransports::intercept(self::getContainer(), 'p2');

        $this->request('POST', '/assets/delete-multiple', self::OWNER, ['ids' => [$id], 'hardDelete' => $hardDelete]);
        $this->assertResponseStatusCodeSame(204);
        $this->assertSame($hardDelete ? [] : [$id => true], $this->getIndexedDeletedFlags([$id]));

        $indexing = InterceptedTransports::intercept(self::getContainer(), 'p1');
        $this->makeFlushFail();
        $this->assertHandlingFails(new AssetsDelete([$id], hardDelete: $hardDelete));

        $reindexed = self::getIndexedObjects($indexing);
        $this->assertSame([[Asset::class => [Operation::Upsert->value => [$id]]]], $reindexed);
        // Another worker handles the message, without the pending changes of the failed batch
        self::getEntityManager()->clear();
        self::getService(SearchIndexer::class)->index($reindexed[0], 1, []);
        self::waitForESIndex('asset');
        $this->assertSame([$id => $hardDelete], $this->getIndexedDeletedFlags([$id]), 'The index reflects the database');
    }

    /**
     * The reindexing fails too with a closed entity manager: what made the batch fail is still thrown.
     */
    #[DataProvider('hardDeleteProvider')]
    public function testAFailedReindexingDoesNotHideTheFailureOfTheBatch(bool $hardDelete): void
    {
        [$id] = $this->createIndexedAssets(1, trashed: $hardDelete);

        $this->makeFlushFail(closeEntityManager: true);
        $this->assertHandlingFails(new AssetsDelete([$id], hardDelete: $hardDelete));
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function hardDeleteProvider(): iterable
    {
        yield 'trash' => [false];
        yield 'permanent deletion' => [true];
    }

    public function testTheAssetsWhoseDeletionCannotBeQueuedAreIndexedAgain(): void
    {
        $ids = array_map(static fn (): string => Uuid::uuid4()->toString(), range(1, AssetDeletionScheduler::BATCH_SIZE + 10));
        $indexing = InterceptedTransports::intercept(self::getContainer(), 'p1');
        $scheduler = self::getService(AssetDeletionScheduler::class);
        // Not intercepted, p2 handles the message when it is dispatched: its failure is the one of the dispatch
        $this->makeFlushFail();

        try {
            $scheduler->trash($ids);
            $this->fail('The failure must be thrown');
        } catch (\Exception $e) {
            $this->assertStringContainsString(self::FAILURE, $e->getMessage());
        }

        $this->assertContains([Asset::class => [Operation::Upsert->value => $ids]], self::getIndexedObjects($indexing));
    }

    /**
     * @return list<string>
     */
    private function createIndexedAssets(int $count, bool $trashed = false): array
    {
        $this->createOwnedWorkspace();
        $ids = [];
        for ($i = 0; $i < $count; ++$i) {
            $asset = $this->createAsset(['ownerId' => self::OWNER, 'no_flush' => true]);
            if ($trashed) {
                $asset->setDeletedAt(new \DateTimeImmutable());
            }
            $ids[] = $asset->getId();
        }
        self::getEntityManager()->flush();
        $this->indexAssets();

        return $ids;
    }

    private function indexAssets(): void
    {
        self::forceNewEntitiesToBeIndexed();
        self::waitForESIndex('asset');
    }

    private function makeFlushFail(bool $closeEntityManager = false): void
    {
        self::getEntityManager()->getEventManager()->addEventListener(Events::onFlush, new readonly class(self::FAILURE, $closeEntityManager) {
            public function __construct(private string $message, private bool $closeEntityManager)
            {
            }

            public function onFlush(OnFlushEventArgs $args): void
            {
                if ($this->closeEntityManager) {
                    $args->getObjectManager()->close();
                }

                throw new \RuntimeException($this->message);
            }
        });
    }

    private function assertHandlingFails(AssetsDelete $message): void
    {
        $failure = null;
        try {
            self::getService(AssetsDeleteHandler::class)($message);
        } catch (\Throwable $e) {
            $failure = $e;
        }

        $this->assertInstanceOf(\RuntimeException::class, $failure);
        $this->assertSame(self::FAILURE, $failure->getMessage());
    }

    /**
     * @return list<AssetsDelete>
     */
    private static function getDeletions(InterceptedTransports $queue): array
    {
        $messages = [];
        foreach ($queue->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof AssetsDelete) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    /**
     * @return list<array<class-string, array<int|string, string[]>>> the objects of each message: IDs by class and operation
     */
    private static function getIndexedObjects(InterceptedTransports $queue): array
    {
        $objects = [];
        foreach ($queue->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof ESIndex) {
                $objects[] = $message->getObjects();
            }
        }

        return $objects;
    }

    /**
     * Reads the index as it is, without refreshing it.
     *
     * @param string[] $ids
     *
     * @return array<string, bool> the "deleted" flag of the documents found, by asset ID
     */
    private function getIndexedDeletedFlags(array $ids): array
    {
        $flags = [];
        foreach (self::$documentIndices['asset']->search(new Query(new Query\Terms('_id', $ids)))->getResults() as $result) {
            $flags[$result->getId()] = $result->getData()['deleted'];
        }

        return array_replace(array_intersect_key(array_flip($ids), $flags), $flags);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return string[]
     */
    private function searchIds(array $query = []): array
    {
        $response = $this->request('GET', '/assets', self::OWNER, null, ['query' => $query]);
        $this->assertResponseIsSuccessful();

        return array_column($response->toArray()['member'], 'id');
    }
}
