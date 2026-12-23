<?php

declare(strict_types=1);

namespace App\Tests\Functional\PerfDataset;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\Workflow\State\JobState as JobStateModel;
use Alchemy\Workflow\State\WorkflowState as WorkflowStateModel;
use Alchemy\WorkflowBundle\Entity\JobState;
use App\Attribute\Version\AttributeHistoryReplayer;
use App\Elasticsearch\AssetSearch;
use App\Elasticsearch\NoWorkspaceAllowedException;
use App\Entity\Admin\OperationTask;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeVersion;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\Workspace;
use App\Entity\Integration\WorkspaceIntegration;
use App\Entity\Workflow\WorkflowState;
use App\PerfDataset\DatasetConfig;
use App\PerfDataset\DatasetSchema;
use App\PerfDataset\DumpReader;
use App\PerfDataset\KeycloakScript;
use App\PerfDataset\Skeleton;
use App\PerfDataset\WorkerPool;
use App\Service\Workspace\TermsManager;
use App\Service\Workspace\WorkspaceCreator;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Search\SearchTestTrait;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\BooleanType;
use Elastica\Index;
use Elastica\Query;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;

/**
 * Generates a small dataset, loads it and uses it the way the application does: through
 * the foreign keys, the ORM and the search index.
 */
final class PerfDatasetGenerateTest extends AbstractDataboxTestCase
{
    use SearchTestTrait;

    private const int ASSETS = 400;

    private string $directory;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        $this->directory = self::getContainer()->getParameter('kernel.cache_dir').'/perf-dataset-test';
        new Filesystem()->remove($this->directory);
    }

    #[\Override]
    protected function tearDown(): void
    {
        new Filesystem()->remove($this->directory);
        parent::tearDown();
    }

    public function testGeneratedDatasetIsCompleteConsistentAndSearchable(): void
    {
        $tester = $this->generate();
        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        // Replacing the database is a dev-only shortcut: elsewhere the command only says how to load the dump
        $this->assertStringContainsString('psql', $tester->getDisplay());

        $config = DatasetConfig::read($this->directory);
        foreach ($config->files() as $file) {
            $this->assertFileExists($this->directory.'/'.$file);
        }
        $this->assertStringContainsString($config->users[0]['id'], (string) file_get_contents($this->directory.'/'.KeycloakScript::FILE));

        $connection = self::getEntityManager()->getConnection();
        $filled = $this->load($connection, $config);

        foreach (array_keys(DatasetSchema::COLUMNS) as $table) {
            $this->assertGreaterThan(0, (int) $connection->fetchOne(sprintf('SELECT COUNT(*) FROM "%s"', $table)), sprintf('Table "%s" is empty', $table));
        }
        $this->assertSame(self::ASSETS, (int) $connection->fetchOne('SELECT COUNT(*) FROM "asset"'));
        $this->assertSame([], $connection->fetchAllAssociative('PRAGMA foreign_key_check'));

        // Nullable columns are either filled at least once, or listed as left NULL on purpose
        $leftNull = [];
        foreach (DatasetSchema::COLUMNS as $table => $columns) {
            $never = array_values(array_diff($columns, array_keys($filled[$table] ?? []), DatasetSchema::DEFERRED_COLUMNS[$table] ?? []));
            if ([] !== $never) {
                $leftNull[$table] = $never;
            }
        }
        $this->assertEquals(DatasetSchema::NULL_COLUMNS, $leftNull);
        $this->assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM "collection" c WHERE c."story_asset_id" IS NULL AND EXISTS (SELECT 1 FROM "asset" a WHERE a."story_collection_id" = c."id")'));
        $this->assertNotNull($connection->fetchOne('SELECT "logo_id" FROM "workspace"'));

        $this->assertEveryEntityIsHydrated();
        $this->assertWorkflowStatesAreReadable();
        $this->assertAttributeHistoriesCanBeReplayed();
        $this->assertSkeletonMatchesADefaultWorkspace($config);
        $this->assertNothingIsLeftToTheScheduler($connection);
        $this->assertAssetsAreSearchable($config);
    }

    public function testSameSeedGivesTheSameDump(): void
    {
        $this->generate();
        $first = [];
        foreach (DatasetConfig::read($this->directory)->files() as $file) {
            $first[$file] = $this->fingerprint($file);
        }

        new Filesystem()->remove($this->directory);
        $this->generate();
        foreach ($first as $file => $hash) {
            $this->assertSame($hash, $this->fingerprint($file), $file);
        }

        new Filesystem()->remove($this->directory);
        $this->generate(['--seed' => 2]);
        $this->assertNotSame($first['10-assets-000000.sql'], $this->fingerprint('10-assets-000000.sql'));
    }

    /**
     * @return array<string, mixed>
     */
    private function readManifest(): array
    {
        return json_decode((string) file_get_contents($this->directory.'/'.DatasetConfig::MANIFEST), true, flags: JSON_THROW_ON_ERROR);
    }

    /**
     * Hash of a file of the dump, without the workspace secrets: they are sealed with a random nonce.
     */
    private function fingerprint(string $file): string
    {
        $hash = hash_init('sha256');
        DumpReader::read(
            $this->directory.'/'.$file,
            static function (string $table, string $quotedColumns, string $lines) use ($hash): void {
                if ('workspace_secret' !== $table) {
                    hash_update($hash, $table.$quotedColumns.$lines);
                }
            },
            static function (string $sql) use ($hash): void {
                hash_update($hash, $sql);
            },
        );

        return hash_final($hash);
    }

    public function testPartsWrittenByChildProcessesAreTheSame(): void
    {
        $options = ['assets' => 3000, '--part-size' => 1000];
        $this->generate($options);
        $files = DatasetConfig::read($this->directory)->files();
        $this->assertCount(5, $files);
        $inProcess = array_map($this->fingerprint(...), $files);

        new Filesystem()->remove($this->directory);
        $tester = $this->generate($options + ['--jobs' => 2]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame($inProcess, array_map($this->fingerprint(...), $files));
    }

    public function testResumeKeepsThePartsAlreadyWritten(): void
    {
        $this->generate(['--part-size' => 1000]);
        $this->assertArrayHasKey('rows', $this->readManifest());
        $part = $this->directory.'/10-assets-000000.sql';
        $footer = $this->directory.'/90-footer.sql';
        file_put_contents($part, "-- kept\n");
        unlink($footer);

        $tester = $this->generate(['--part-size' => 1000, '--resume' => true]);

        $this->assertSame(Command::SUCCESS, $tester->getStatusCode(), $tester->getDisplay());
        $this->assertSame("-- kept\n", file_get_contents($part));
        $this->assertFileExists($footer);
        $manifest = $this->readManifest();
        $this->assertArrayNotHasKey('rows', $manifest);
        $this->assertArrayHasKey('bytes', $manifest);

        $tester = $this->generate(['--seed' => 9, '--resume' => true]);
        $this->assertSame(Command::INVALID, $tester->getStatusCode());
    }

    public function testResumeIsRefusedAfterASchemaChange(): void
    {
        $this->generate(['--part-size' => 1000]);
        $manifest = $this->readManifest();
        $manifest['columns']['asset'][] = 'dropped_column';
        file_put_contents($this->directory.'/'.DatasetConfig::MANIFEST, json_encode($manifest, JSON_THROW_ON_ERROR));
        $part = $this->directory.'/10-assets-000000.sql';
        file_put_contents($part, "-- kept\n");

        $tester = $this->generate(['--part-size' => 1000, '--resume' => true]);

        $this->assertSame(Command::INVALID, $tester->getStatusCode());
        $this->assertStringContainsString('change of the database schema', $tester->getDisplay());
        $this->assertSame("-- kept\n", file_get_contents($part));
    }

    public function testTooFewAssetsAreRefused(): void
    {
        $tester = $this->generate(['assets' => 10]);

        $this->assertSame(Command::INVALID, $tester->getStatusCode());
    }

    public function testInvalidOptionsAreRefusedBeforeAnyKeycloakAccountIsCreated(): void
    {
        KeycloakClientTestMock::resetUsers();
        KeycloakClientTestMock::resetGroups();

        foreach ([
            ['--groups' => 0],
            ['--groups' => 1],
            ['--users' => 3],
            ['--part-size' => 0],
            ['--part-size' => 1500],
            ['--end-date' => 'not-a-date'],
        ] as $options) {
            $tester = $this->generate($options + ['--no-keycloak' => false]);

            $this->assertSame(Command::INVALID, $tester->getStatusCode(), json_encode($options, JSON_THROW_ON_ERROR));
        }

        $this->assertSame([], KeycloakClientTestMock::$createdUsers);
        $this->assertSame([], KeycloakClientTestMock::$createdGroups);
        $this->assertFileDoesNotExist($this->directory.'/'.DatasetConfig::MANIFEST);
    }

    public function testImportIsRefusedOutsideDev(): void
    {
        $tester = $this->generate(['--import' => true]);
        $this->assertSame(Command::INVALID, $tester->getStatusCode());
        $this->assertDirectoryDoesNotExist($this->directory);

        $import = new CommandTester(new Application(self::$kernel)->find('app:perf-dataset:import'));
        $import->execute(['directory' => $this->directory, '--force' => true]);
        $this->assertSame(Command::FAILURE, $import->getStatusCode());
        $this->assertStringContainsString('only runs in the dev environment', (string) preg_replace('/\s+/', ' ', $import->getDisplay()));

        // The worker of a parallel import is refused as well when run by hand
        $worker = new CommandTester(new Application(self::$kernel)->find(WorkerPool::WORKER_COMMAND));
        $worker->execute(['action' => 'load', 'directory' => $this->directory, 'part' => 0]);
        $this->assertSame(Command::FAILURE, $worker->getStatusCode());
        $this->assertStringContainsString('only allowed in the dev environment', $worker->getDisplay());
    }

    /**
     * @param array<string, mixed> $options
     */
    private function generate(array $options = []): CommandTester
    {
        $tester = new CommandTester(new Application(self::$kernel)->find('app:perf-dataset:generate'));
        $tester->execute($options + [
            'assets' => self::ASSETS,
            '--no-keycloak' => true,
            '--output-dir' => $this->directory,
            '--end-date' => '2026-06-01',
            '--gzip-level' => 0,
            '--users' => 12,
            '--groups' => 8,
        ], ['interactive' => false]);

        return $tester;
    }

    /**
     * Loads the dump the way psql would: rows in file order, then the statements.
     *
     * @return array<string, array<string, true>> columns having a value in at least one row, by table
     */
    private function load(Connection $connection, DatasetConfig $config): array
    {
        $schemaManager = $connection->createSchemaManager();
        $filled = [];
        $booleans = [];

        // The index keeping one row for everyone per collection is partial, which the SQLite
        // schema of the tests does not render: there it would refuse a second row for a collection
        foreach ($schemaManager->introspectTable('collection_access')->getIndexes() as $index) {
            if ($index->isUnique() && ['collection_id'] === $index->getColumns()) {
                $connection->executeStatement(sprintf('DROP INDEX "%s"', $index->getName()));
            }
        }

        foreach ($config->files() as $file) {
            $connection->beginTransaction();
            DumpReader::read(
                $this->directory.'/'.$file,
                static function (string $table, string $quotedColumns, string $lines) use ($connection, $schemaManager, &$filled, &$booleans): void {
                    $columns = DumpReader::columnNames($quotedColumns);
                    self::assertSame(DatasetSchema::columns($table), $columns);
                    if (!isset($booleans[$table])) {
                        $booleans[$table] = [];
                        $introspected = $schemaManager->introspectTable($table);
                        foreach ($columns as $i => $column) {
                            if ($introspected->getColumn($column)->getType() instanceof BooleanType) {
                                $booleans[$table][] = $i;
                            }
                        }
                    }
                    $sql = sprintf('INSERT INTO "%s" (%s) VALUES (%s)', $table, $quotedColumns, implode(', ', array_fill(0, count($columns), '?')));
                    foreach (explode("\n", rtrim($lines, "\n")) as $line) {
                        $values = DumpReader::decode($line);
                        self::assertCount(count($columns), $values, sprintf('Row of "%s": %s', $table, $line));
                        foreach ($booleans[$table] as $i) {
                            if (null !== $values[$i]) {
                                self::assertContains($values[$i], ['t', 'f']);
                                $values[$i] = 't' === $values[$i] ? 1 : 0;
                            }
                        }
                        foreach ($values as $i => $value) {
                            if (null !== $value) {
                                $filled[$table][$columns[$i]] = true;
                            }
                        }
                        $connection->executeStatement($sql, $values);
                    }
                },
                static function (string $sql) use ($connection): void {
                    $connection->executeStatement($sql);
                },
            );
            $connection->commit();
        }

        return $filled;
    }

    private function assertEveryEntityIsHydrated(): void
    {
        $em = self::getEntityManager();
        $em->clear();
        $loaded = 0;
        foreach ($em->getMetadataFactory()->getAllMetadata() as $metadata) {
            if ($metadata->isMappedSuperclass || $metadata->isEmbeddedClass || $metadata->getReflectionClass()->isAbstract()) {
                continue;
            }
            if (in_array($metadata->getTableName(), DatasetSchema::EXCLUDED_TABLES, true)) {
                continue;
            }
            $entities = $em->getRepository($metadata->getName())->findBy([], null, 20);
            $this->assertNotEmpty($entities, $metadata->getName());
            $loaded += count($entities);
            $em->clear();
        }

        $this->assertGreaterThan(500, $loaded);
    }

    private function assertWorkflowStatesAreReadable(): void
    {
        $em = self::getEntityManager();
        $statuses = [];
        $taskIds = [];
        foreach ($em->getRepository(WorkflowState::class)->findAll() as $entity) {
            $state = unserialize($entity->getState());
            $this->assertInstanceOf(WorkflowStateModel::class, $state);
            $this->assertSame($entity->getId(), $state->getId());
            $this->assertSame($entity->getStatus(), $state->getStatus());
            $this->assertSame('asset_ingest', $state->getEvent()->getName());
            $statuses[$state->getStatus()] = true;

            // The columns the application derives from the state
            $derived = new WorkflowState($entity->getId());
            $derived->setState($state, $em);
            $this->assertSame($derived->getType(), $entity->getType());
            $this->assertSame($derived->getWorkspaceId(), $entity->getWorkspaceId());
            $this->assertSame($derived->getOperationTaskId(), $entity->getOperationTaskId());
            if (null !== $entity->getOperationTaskId()) {
                $taskIds[$entity->getOperationTaskId()] = true;
            }
        }
        $this->assertCount(4, $statuses);
        $this->assertCount(1, $taskIds);
        $this->assertSame('ingest_workspace_assets', $em->find(OperationTask::class, array_key_first($taskIds))?->getTask());

        $jobs = $em->getRepository(JobState::class)->findBy([], null, 50);
        foreach ($jobs as $entity) {
            $state = unserialize($entity->getState());
            $this->assertInstanceOf(JobStateModel::class, $state);
            $this->assertSame($entity->getStatus(), $state->getStatus());
        }
        $em->clear();
    }

    private function assertAttributeHistoriesCanBeReplayed(): void
    {
        $em = self::getEntityManager();
        $histories = [];
        $patches = 0;
        foreach ($em->getRepository(AttributeVersion::class)->findAll() as $version) {
            $histories[$version->getAsset()->getId().'|'.$version->getDefinition()->getId()][] = [
                'id' => $version->getId(),
                'sequence' => $version->getSequence(),
                'removed' => $version->getRemoved(),
                'added' => $version->getAdded(),
                'patch' => $version->getPatch(),
                'baseHash' => $version->getBaseHash(),
                'resultHash' => $version->getResultHash(),
            ];
            $patches += null !== $version->getPatch() ? 1 : 0;
        }
        $this->assertGreaterThan(0, $patches);

        // Every history ends on a removed value: it applies to an attribute without value
        $replayer = self::getService(AttributeHistoryReplayer::class);
        foreach ($histories as $versions) {
            $result = $replayer->rewind([], $versions);
            $this->assertFalse($result->broken);
            $this->assertTrue($result->clean);
            $this->assertCount(1 === count($versions) ? 1 : 0, $result->state);
        }
        $em->clear();
    }

    /**
     * The generated workspace starts from what the application gives to a new workspace.
     */
    private function assertSkeletonMatchesADefaultWorkspace(DatasetConfig $config): void
    {
        $em = self::getEntityManager();
        $skeleton = Skeleton::build($config);

        $reference = new Workspace();
        $reference->setName('Reference');
        $reference->setSlug('reference');
        $reference->setOwnerId('reference-owner');
        $reference->setFileAnalysisRequired(true);
        $defaults = self::getService(WorkspaceCreator::class)->createWorkspace($reference);

        $describe = static fn (RenditionDefinition $definition): array => [
            'buildMode' => $definition->getBuildMode(),
            'definition' => $definition->getDefinition(),
            'main' => $definition->isUseAsMain(),
            'preview' => $definition->isUseAsPreview(),
            'thumbnail' => $definition->isUseAsThumbnail(),
            'animatedThumbnail' => $definition->isUseAsAnimatedThumbnail(),
            'source' => $definition->isUseAsSource(),
            'buildFirst' => $definition->isBuildFirst(),
            'substitutable' => $definition->isSubstitutable(),
            'target' => $definition->getTarget(),
            'parent' => $definition->getParent()?->getKey(),
        ];
        $this->assertSame(Skeleton::RENDITION_KEYS, array_keys($defaults->renditionDefinitions));
        foreach ($defaults->renditionDefinitions as $key => $expected) {
            $generated = $em->find(RenditionDefinition::class, $skeleton->renditions[$key]);
            $this->assertInstanceOf(RenditionDefinition::class, $generated);
            $this->assertSame($key, $generated->getKey());
            $this->assertEquals($describe($expected), $describe($generated), sprintf('Rendition "%s"', $key));
        }

        $name = $em->getRepository(AttributeDefinition::class)->findOneBy(['workspace' => $skeleton->workspaceId, 'slug' => 'name']);
        $this->assertInstanceOf(AttributeDefinition::class, $name);
        $expectedName = $defaults->nameAttributeDefinition;
        $this->assertSame($expectedName->getType(), $name->getType());
        $this->assertSame($expectedName->getNamePriority(), $name->getNamePriority());
        $this->assertSame($expectedName->isFillFromName(), $name->isFillFromName());
        $this->assertEquals($expectedName->getTarget(), $name->getTarget());

        $needs = static fn (WorkspaceIntegration $integration): array => [
            $integration->getIntegration(),
            $integration->isEnabled(),
            array_map(static fn (WorkspaceIntegration $need): ?string => $need->getIntegration(), $integration->getNeeds()->toArray()),
        ];
        foreach ($defaults->integrations as $key => $expected) {
            $generated = $em->find(WorkspaceIntegration::class, $skeleton->integrations[$key]);
            $this->assertInstanceOf(WorkspaceIntegration::class, $generated);
            $this->assertEqualsCanonicalizing($needs($expected), $needs($generated), sprintf('Integration "%s"', $key));
        }

        // The reference workspace was only persisted to be compared
        $em->clear();
    }

    private function assertNothingIsLeftToTheScheduler(Connection $connection): void
    {
        $this->assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM "saved_search_automation" WHERE "enabled" = 1 AND ("schedule" IS NOT NULL OR "next_run_at" IS NOT NULL)'));
        $this->assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM "webhook" WHERE "active" = 1'));
        $this->assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM "remote_inbox_file" WHERE "status" = \'pending\''));
        $this->assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM "multipart_upload" WHERE "complete" = 0 AND "consumed_at" IS NULL'));
        $this->assertSame(0, (int) $connection->fetchOne('SELECT COUNT(*) FROM "notifier_broadcast" WHERE "completed_at" IS NULL'));

        $workspace = self::getEntityManager()->getRepository(Workspace::class)->findOneBy([]);
        $this->assertInstanceOf(Workspace::class, $workspace);
        $this->assertGreaterThan(DatasetConfig::SPAN_YEARS * 366, $workspace->getTrashRetentionDelay());
        $this->assertNull(self::getService(TermsManager::class)->getCurrentTerms($workspace));
        self::getEntityManager()->clear();
    }

    private function assertAssetsAreSearchable(DatasetConfig $config): void
    {
        self::bootSearch(self::$kernel);

        /** @var Index $index */
        $index = self::getContainer()->get('fos_elastica.index.asset');
        $this->assertSame(self::ASSETS, $index->count(new Query(new Query\MatchAll())));

        $users = $config->users;
        $groups = array_column($config->groups, 'id');
        $groupsOf = static fn (int $user): array => array_map(static fn (int $g): string => $groups[$g], DatasetConfig::groupIndexesOfUser($user, count($groups)));

        $owner = $this->countVisible($users[0]['id'], $groupsOf(0));
        $this->assertGreaterThan(self::ASSETS / 2, $owner);
        $this->assertLessThan(self::ASSETS, $owner, 'Deleted assets are not listed');

        // In the press group: reads the workspace through an attribute filter rule
        $this->assertSame([4], DatasetConfig::groupIndexesOfUser(4, count($groups)));
        $press = $this->countVisible($users[4]['id'], $groupsOf(4));
        $this->assertGreaterThan(0, $press);
        $this->assertLessThan($owner, $press);

        // In no group and granted nothing but a few assets
        $this->assertSame([], $groupsOf(3 + 5));
        $this->assertLessThan($press, $this->countVisible('00000000-0000-4000-8000-00000000dead', []));

        [$result] = self::getService(AssetSearch::class)->search($users[0]['id'], $groupsOf(0), ['query' => 'the', 'limit' => 10]);
        $this->assertGreaterThan(0, count($result));
    }

    /**
     * @param list<string> $groupIds
     */
    private function countVisible(string $userId, array $groupIds): int
    {
        try {
            $filterQueries = self::getService(AssetSearch::class)->createBaseFilterQueries($userId, $groupIds);
        } catch (NoWorkspaceAllowedException) {
            return 0;
        }

        $boolQuery = new Query\BoolQuery();
        foreach ($filterQueries as $filterQuery) {
            $boolQuery->addFilter($filterQuery);
        }

        /** @var Index $index */
        $index = self::getContainer()->get('fos_elastica.index.asset');

        return $index->count(new Query($boolQuery));
    }
}
