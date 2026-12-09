<?php

declare(strict_types=1);

namespace App\Tests\Functional\ElasticSearch;

use Alchemy\ESBundle\Indexer\IndexPersister;
use Alchemy\ESBundle\Listener\DeferredIndexListener;
use Alchemy\TestBundle\Helper\ApiTestTrait;
use Alchemy\TestBundle\Helper\FixturesTrait;
use App\Elasticsearch\PopulateIndexGuard;
use App\Elasticsearch\PopulateLockManager;
use App\Entity\Admin\PopulatePass;
use App\Entity\Core\Asset;
use App\Tests\Functional\DataboxTestTrait;
use Doctrine\ORM\EntityManagerInterface;
use FOS\ElasticaBundle\Persister\Event\PostInsertObjectsEvent;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\HttpKernel\KernelInterface;

/**
 * With --switch-first, the alias points to the new, empty index before it is filled, and
 * stays there: at the end of the populate, and after a failure.
 */
final class PopulateSwitchFirstTest extends KernelTestCase
{
    use FixturesTrait;
    use DataboxTestTrait;
    use ApiTestTrait;
    use AliasedIndexTestTrait;

    private const string INDEX = 'asset';

    /**
     * @param array<string, mixed> $options
     */
    #[\Override]
    protected static function bootKernel(array $options = []): KernelInterface
    {
        return static::bootKernelWithFixtures($options);
    }

    protected function setUp(): void
    {
        self::bootKernel();
        $this->deletePasses();
        $this->useAlias(self::INDEX);
    }

    protected function tearDown(): void
    {
        $this->deletePasses();
        static::getContainer()->get(PopulateLockManager::class)->forceRelease(self::INDEX, evenIfAlive: true);
        $this->restorePlainIndex(self::INDEX);
        $this->defaultWorkspace = null;
        $this->defaultAttributePolicy = null;
        parent::tearDown();
    }

    public function testTheAliasIsSwitchedBeforeTheIndexIsFilled(): void
    {
        $em = self::getEntityManager();
        $workspace = $this->getOrCreateDefaultWorkspace();
        $renamedId = $this->createAsset(['name' => 'Before', 'workspace' => $workspace])->getId();
        $otherIds = [
            $this->createAsset(['name' => 'Other 1', 'workspace' => $workspace])->getId(),
            $this->createAsset(['name' => 'Other 2', 'workspace' => $workspace])->getId(),
        ];
        $em->clear();

        $aliasedBefore = $this->createAliasedIndex(self::INDEX);
        static::getContainer()->get(DeferredIndexListener::class)->flush();

        $aliasedDuring = null;
        $oldIndexExistsDuring = null;
        $liveDocument = null;
        $listener = function () use (&$aliasedDuring, &$oldIndexExistsDuring, &$liveDocument, $aliasedBefore, $renamedId): void {
            if (null !== $aliasedDuring) {
                return;
            }
            $aliasedDuring = $this->getAliasedIndex(self::INDEX);
            $oldIndexExistsDuring = $this->getIndexGuard()->exists($aliasedBefore);

            // a live write (the name is not stored: it only changes the document)
            $container = static::getContainer();
            $asset = $container->get(EntityManagerInterface::class)->find(Asset::class, $renamedId);
            $asset->name = 'After';
            $container->get(IndexPersister::class)->replaceMany(Asset::class, [$asset]);
            $liveDocument = $this->getEsClient()->get(['index' => $this->getAliasName(self::INDEX), 'id' => $renamedId])->asArray()['_source'] ?? null;
        };

        $this->withPostInsertListener($listener, function (): void {
            $this->assertSame(0, $this->populate(switchFirst: true, maxPerPage: 1));
        });

        $this->assertNotNull($aliasedDuring, 'the first page was inserted');
        $this->assertNotSame($aliasedBefore, $aliasedDuring, 'the alias points to the new index from the first page');
        $this->assertFalse($oldIndexExistsDuring, 'the old index is deleted by the switch');
        $this->assertSame($aliasedDuring, $this->getAliasedIndex(self::INDEX), 'the alias is not switched a second time');
        $this->assertTrue($this->getIndexGuard()->exists($aliasedDuring));

        $this->assertSame('After', $liveDocument['suggestion'] ?? null, 'the live write reaches the new index through the alias');
        $this->assertCount(3, $this->getDocuments([$renamedId, ...$otherIds]), 'the index is filled');

        $em->clear();
        $passes = $em->getRepository(PopulatePass::class)->findBy(['indexName' => self::INDEX]);
        $this->assertCount(1, $passes);
        $this->assertNull($passes[0]->getError());
        $this->assertNotNull($passes[0]->getEndedAt());
        $this->assertTrue($passes[0]->getStats()['switchedFirst'] ?? null);
        $this->assertSame(1, $passes[0]->getStats()['replayedDocuments'] ?? null, 'the writes made during the populate are replayed');

        $this->assertFalse(static::getContainer()->get(PopulateLockManager::class)->isLocked(self::INDEX));
    }

    public function testAFailureLeavesThePartialIndexBehindTheAlias(): void
    {
        $workspace = $this->getOrCreateDefaultWorkspace();
        foreach (['One', 'Two', 'Three'] as $name) {
            $this->createAsset(['name' => $name, 'workspace' => $workspace]);
        }
        self::getEntityManager()->clear();

        $aliasedBefore = $this->createAliasedIndex(self::INDEX);
        static::getContainer()->get(DeferredIndexListener::class)->flush();

        $listener = function (PostInsertObjectsEvent $event): void {
            if (2 === $event->getPager()->getCurrentPage()) {
                throw new \RuntimeException('Page 2 failed');
            }
        };

        $this->withPostInsertListener($listener, function (): void {
            try {
                $this->populate(switchFirst: true, maxPerPage: 1, catchExceptions: false);
                $this->fail('the failure stops the populate');
            } catch (\RuntimeException $e) {
                $this->assertSame('Page 2 failed', $e->getMessage());
            }
        });

        $aliased = $this->getAliasedIndex(self::INDEX);
        $this->assertNotNull($aliased);
        $this->assertNotSame($aliasedBefore, $aliased, 'the alias still points to the partial index');
        $this->assertTrue($this->getIndexGuard()->exists($aliased), 'the partial index is kept');
        $this->assertFalse($this->getIndexGuard()->exists($aliasedBefore), 'the old index is gone');

        $em = self::getEntityManager();
        $em->clear();
        $passes = $em->getRepository(PopulatePass::class)->findBy(['indexName' => self::INDEX]);
        $this->assertCount(1, $passes);
        $this->assertSame('Page 2 failed', $passes[0]->getError());
        $this->assertNotNull($passes[0]->getEndedAt());
        $this->assertTrue($passes[0]->getStats()['switchedFirst'] ?? null);

        $this->assertFalse(static::getContainer()->get(PopulateLockManager::class)->isLocked(self::INDEX));
    }

    public function testSwitchFirstIsRefusedWithoutReset(): void
    {
        $aliasedBefore = $this->createAliasedIndex(self::INDEX);

        try {
            $this->populate(switchFirst: true, catchExceptions: false, noReset: true);
            $this->fail('--switch-first needs the new index that --no-reset does not create');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('--switch-first', $e->getMessage());
            $this->assertStringContainsString('--no-reset', $e->getMessage());
        }

        $this->assertSame($aliasedBefore, $this->getAliasedIndex(self::INDEX), 'the alias is not switched');
        $this->assertFalse(static::getContainer()->get(PopulateLockManager::class)->isLocked(self::INDEX));
    }

    public function testTheOptionIsDescribedInTheHelp(): void
    {
        foreach ([
            ['command' => 'fos:elastica:populate', '--help' => true],
            ['command' => 'help', 'command_name' => 'fos:elastica:populate'],
        ] as $input) {
            $application = new Application(static::$kernel);
            $application->setAutoExit(false);
            // unlike Application::run(), not muted by the SHELL_VERBOSITY of the tests
            $tester = new ApplicationTester($application);

            $this->assertSame(0, $tester->run($input));
            $this->assertStringContainsString('--switch-first', $tester->getDisplay());
        }
    }

    private function getIndexGuard(): PopulateIndexGuard
    {
        return static::getContainer()->get(PopulateIndexGuard::class);
    }

    /**
     * @param list<string> $ids
     *
     * @return array<string, array<string, mixed>> id => source, from the index the alias points to
     */
    private function getDocuments(array $ids): array
    {
        $client = $this->getEsClient();
        $client->indices()->refresh(['index' => $this->getAliasName(self::INDEX)]);
        $response = $client->search([
            'index' => $this->getAliasName(self::INDEX),
            'body' => [
                'query' => ['ids' => ['values' => $ids]],
                'size' => \count($ids),
            ],
        ])->asArray();

        $documents = [];
        foreach ($response['hits']['hits'] as $hit) {
            $documents[$hit['_id']] = $hit['_source'];
        }

        return $documents;
    }

    private function withPostInsertListener(callable $listener, callable $run): void
    {
        /** @var EventDispatcherInterface $dispatcher */
        $dispatcher = static::getContainer()->get(EventDispatcherInterface::class);
        // after PopulatePassListener::afterPageReleased (-1536)
        $dispatcher->addListener(PostInsertObjectsEvent::class, $listener, -2048);
        try {
            $run();
        } finally {
            $dispatcher->removeListener(PostInsertObjectsEvent::class, $listener);
        }
    }

    private function populate(bool $switchFirst, ?int $maxPerPage = null, bool $catchExceptions = true, bool $noReset = false): int
    {
        $application = new Application(static::$kernel);
        $application->setAutoExit(false);
        $application->setCatchExceptions($catchExceptions);

        $arguments = [
            'command' => 'fos:elastica:populate',
            '--index' => self::INDEX,
            '--no-interaction' => true,
        ];
        if ($switchFirst) {
            $arguments['--switch-first'] = true;
        }
        if ($noReset) {
            $arguments['--no-reset'] = true;
        }
        if (null !== $maxPerPage) {
            $arguments['--max-per-page'] = $maxPerPage;
        }

        return $application->run(new ArrayInput($arguments), new NullOutput());
    }

    private function deletePasses(): void
    {
        $em = self::getEntityManager();
        $em->createQuery(sprintf('DELETE FROM %s p WHERE p.indexName = :i', PopulatePass::class))
            ->setParameter('i', self::INDEX)
            ->execute();
        $em->clear();
    }
}
