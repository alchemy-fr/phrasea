<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Command;

use Doctrine\Migrations\DependencyFactory;
use Doctrine\Migrations\Metadata\Storage\TableMetadataStorageConfiguration;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Tells bin/migrate.sh whether the application database is already installed.
 *
 * - "installed" as soon as one migration is recorded: the database is upgraded;
 * - "fresh" when no migration is recorded and the database holds no other table
 *   than the migrations one: the schema is created and the migrations are
 *   marked as executed;
 * - "partial" when no migration is recorded but other tables exist: either an
 *   installation interrupted before its last step, which bin/migrate.sh resumes
 *   once it checked that the schema matches the mapping, or a database it must
 *   not touch (restored without its migrations table, another application…).
 *
 * The connection and the table are the ones of the Doctrine migrations
 * configuration (the table name differs between the applications). The
 * database must exist (doctrine:database:create runs first).
 */
#[AsCommand('alchemy:migrate:state', description: 'Print "installed", "fresh" or "partial" depending on the recorded Doctrine migrations and the existing tables')]
class MigrateStateCommand extends Command
{
    public const string STATE_INSTALLED = 'installed';
    public const string STATE_FRESH = 'fresh';
    public const string STATE_PARTIAL = 'partial';

    public function __construct(
        #[Autowire(service: 'doctrine.migrations.dependency_factory')]
        private readonly DependencyFactory $dependencyFactory,
    ) {
        parent::__construct();
    }

    public function __invoke(OutputInterface $output): int
    {
        $output->writeln($this->getState());

        return Command::SUCCESS;
    }

    public function getState(): string
    {
        $connection = $this->dependencyFactory->getConnection();
        $migrationsTable = $this->getMigrationsTableName();

        $existingMigrationsTable = null;
        $hasOtherTables = false;
        foreach ($connection->createSchemaManager()->introspectTableNames() as $tableName) {
            $name = $tableName->getUnqualifiedName()->getValue();
            if (0 === strcasecmp($name, $migrationsTable)) {
                $existingMigrationsTable = $name;
            } else {
                $hasOtherTables = true;
            }
        }

        if (null !== $existingMigrationsTable) {
            $count = (int) $connection->fetchOne(sprintf('SELECT COUNT(*) FROM %s', $connection->quoteSingleIdentifier($existingMigrationsTable)));
            if ($count > 0) {
                return self::STATE_INSTALLED;
            }
        }

        return $hasOtherTables ? self::STATE_PARTIAL : self::STATE_FRESH;
    }

    private function getMigrationsTableName(): string
    {
        $storage = $this->dependencyFactory->getConfiguration()->getMetadataStorageConfiguration();
        if (!$storage instanceof TableMetadataStorageConfiguration) {
            $storage = new TableMetadataStorageConfiguration();
        }

        return $storage->getTableName();
    }
}
