<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Tests\Command;

use Alchemy\CoreBundle\Command\MigrateStateCommand;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\Migrations\Configuration\Configuration;
use Doctrine\Migrations\Configuration\Connection\ExistingConnection;
use Doctrine\Migrations\Configuration\Migration\ExistingConfiguration;
use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Metadata\Storage\TableMetadataStorageConfiguration;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class MigrateStateCommandTest extends TestCase
{
    private Connection $connection;

    protected function setUp(): void
    {
        $this->connection = DriverManager::getConnection([
            'driver' => 'pdo_sqlite',
            'memory' => true,
        ]);
    }

    protected function tearDown(): void
    {
        $this->connection->close();
    }

    public static function tableNameProvider(): array
    {
        return [
            'default table' => [null, 'doctrine_migration_versions'],
            'custom table' => ['migration_versions', 'migration_versions'],
        ];
    }

    #[DataProvider('tableNameProvider')]
    public function testFreshWithoutMigrationsTable(?string $configuredTable, string $table): void
    {
        $this->assertState(MigrateStateCommand::STATE_FRESH, $configuredTable);
    }

    #[DataProvider('tableNameProvider')]
    public function testFreshWithEmptyMigrationsTable(?string $configuredTable, string $table): void
    {
        $this->createMigrationsTable($table);

        $this->assertState(MigrateStateCommand::STATE_FRESH, $configuredTable);
    }

    #[DataProvider('tableNameProvider')]
    public function testInstalledWithRecordedMigration(?string $configuredTable, string $table): void
    {
        $this->createMigrationsTable($table);
        $this->connection->insert($table, [
            'version' => 'DoctrineMigrations\\Version20240101000000',
        ]);

        $this->assertState(MigrateStateCommand::STATE_INSTALLED, $configuredTable);
    }

    #[DataProvider('tableNameProvider')]
    public function testInstalledWithOtherTables(?string $configuredTable, string $table): void
    {
        $this->createMigrationsTable($table);
        $this->connection->insert($table, [
            'version' => 'DoctrineMigrations\\Version20240101000000',
        ]);
        $this->createOtherTable();

        $this->assertState(MigrateStateCommand::STATE_INSTALLED, $configuredTable);
    }

    #[DataProvider('tableNameProvider')]
    public function testPartialWithOtherTablesAndEmptyMigrationsTable(?string $configuredTable, string $table): void
    {
        $this->createMigrationsTable($table);
        $this->createOtherTable();

        $this->assertState(MigrateStateCommand::STATE_PARTIAL, $configuredTable);
    }

    #[DataProvider('tableNameProvider')]
    public function testPartialWithOtherTablesWithoutMigrationsTable(?string $configuredTable, string $table): void
    {
        $this->createOtherTable();

        $this->assertState(MigrateStateCommand::STATE_PARTIAL, $configuredTable);
    }

    public function testMigrationsTableNameIsCaseInsensitive(): void
    {
        $this->createMigrationsTable('Migration_Versions');

        $this->assertState(MigrateStateCommand::STATE_FRESH, 'migration_versions');
    }

    public function testIgnoresAnotherMigrationsTable(): void
    {
        $this->createMigrationsTable('doctrine_migration_versions');
        $this->connection->insert('doctrine_migration_versions', [
            'version' => 'DoctrineMigrations\\Version20240101000000',
        ]);

        // The migrations of another configuration are a table like any other.
        $this->assertState(MigrateStateCommand::STATE_PARTIAL, 'migration_versions');
    }

    private function createOtherTable(): void
    {
        $this->connection->executeStatement('CREATE TABLE asset (id VARCHAR(36) NOT NULL PRIMARY KEY)');
    }

    private function createMigrationsTable(string $table): void
    {
        $this->connection->executeStatement(sprintf(
            'CREATE TABLE %s (version VARCHAR(191) NOT NULL PRIMARY KEY, executed_at DATETIME DEFAULT NULL, execution_time INTEGER DEFAULT NULL)',
            $table,
        ));
    }

    private function assertState(string $expected, ?string $configuredTable): void
    {
        $configuration = new Configuration();
        if (null !== $configuredTable) {
            $storage = new TableMetadataStorageConfiguration();
            $storage->setTableName($configuredTable);
            $configuration->setMetadataStorageConfiguration($storage);
        }

        $dependencyFactory = DependencyFactory::fromConnection(
            new ExistingConfiguration($configuration),
            new ExistingConnection($this->connection),
        );

        $tester = new CommandTester(new MigrateStateCommand($dependencyFactory));

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertSame($expected, trim($tester->getDisplay()));
    }
}
