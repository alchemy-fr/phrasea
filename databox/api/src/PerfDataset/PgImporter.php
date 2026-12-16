<?php

declare(strict_types=1);

namespace App\PerfDataset;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;

/**
 * Replaces the content of the database with a dump, through the connection of the application.
 *
 * The rows go through COPY, the statements of the dump are run as they are. The database
 * keeps its schema: only the data are replaced, and the migration versions are left alone.
 */
final readonly class PgImporter
{
    public const string INDEX_JOURNAL = 'index-journal.sql';

    public function __construct(
        private Connection $connection,
        private WorkerPool $workerPool,
    ) {
    }

    /**
     * Checks everything that can be checked before the first write.
     */
    public function preflight(string $directory): DatasetConfig
    {
        if (!$this->connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            throw new \RuntimeException('A dump can only be imported into PostgreSQL');
        }

        $config = DatasetConfig::read($directory);
        foreach ($config->files() as $file) {
            if (!is_file($directory.'/'.$file)) {
                throw new \RuntimeException(sprintf('The dump is incomplete: "%s" is missing. Run the generation again with --resume.', $file));
            }
        }

        $manifest = json_decode((string) file_get_contents($directory.'/'.DatasetConfig::MANIFEST), true, flags: JSON_THROW_ON_ERROR);
        $differences = self::compareColumns($manifest['columns'] ?? [], $this->databaseColumns());
        if ([] !== $differences) {
            throw new \RuntimeException("The dump does not match the schema of the database (generate it again after the migrations):\n - ".implode("\n - ", $differences));
        }

        return $config;
    }

    /**
     * @param array<string, list<string>> $dump     columns of the dump, by table
     * @param array<string, list<string>> $database columns of the database, by table
     *
     * @return list<string> what differs, in plain words
     */
    public static function compareColumns(array $dump, array $database): array
    {
        $differences = [];
        foreach ($database as $table => $columns) {
            if (in_array($table, DatasetSchema::EXCLUDED_TABLES, true)) {
                continue;
            }
            if (!isset($dump[$table])) {
                $differences[] = sprintf('table "%s" is not in the dump', $table);
                continue;
            }
            $columns = array_values(array_diff($columns, DatasetSchema::IDENTITY_COLUMNS[$table] ?? []));
            foreach (array_diff($columns, $dump[$table]) as $column) {
                $differences[] = sprintf('column "%s"."%s" is not in the dump', $table, $column);
            }
            foreach (array_diff($dump[$table], $columns) as $column) {
                $differences[] = sprintf('column "%s"."%s" is not in the database', $table, $column);
            }
        }
        foreach (array_diff_key($dump, $database) as $table => $columns) {
            $differences[] = sprintf('table "%s" is not in the database', $table);
        }

        return $differences;
    }

    /**
     * @return array{host: string, database: string, workspaces: int, assets: int}
     */
    public function describeTarget(): array
    {
        $params = $this->connection->getParams();

        return [
            'host' => (string) ($params['host'] ?? 'localhost'),
            'database' => (string) $this->connection->getDatabase(),
            'workspaces' => (int) $this->connection->fetchOne('SELECT COUNT(*) FROM "workspace"'),
            // An estimate: counting the rows of a big table takes minutes
            'assets' => max(0, (int) $this->connection->fetchOne('SELECT reltuples::bigint FROM pg_class WHERE oid = \'"asset"\'::regclass')),
        ];
    }

    /**
     * @param callable(string $step, ?int $part): void $onProgress
     *
     * @return array<string, int> rows loaded, by table
     */
    public function import(string $directory, int $jobs, bool $fast, callable $onProgress): array
    {
        $config = $this->preflight($directory);
        $replica = $fast && $this->canDisableTriggers();

        $onProgress('truncate', null);
        $this->truncate();

        $counts = [];
        $add = static function (array $loaded) use (&$counts): void {
            foreach ($loaded as $table => $count) {
                $counts[$table] = ($counts[$table] ?? 0) + (int) $count;
            }
        };

        $onProgress('header', null);
        $add($this->loadFile($directory.'/'.$config->headerFile(), false));

        if ($fast) {
            $onProgress('drop-indexes', null);
            $this->dropIndexes($directory);
        }

        $parts = $config->partCount();
        if ($jobs <= 1) {
            for ($part = 0; $part < $parts; ++$part) {
                $add($this->loadFile($directory.'/'.$config->partFile($part), $replica));
                $onProgress('part', $part);
            }
        } else {
            // Workers may load the parts in any order: each one holds its own stories and files
            $tasks = [];
            for ($part = 0; $part < $parts; ++$part) {
                $tasks[] = ['load', $directory, (string) $part, ...($replica ? ['--replica'] : [])];
            }
            $this->workerPool->run($tasks, $jobs, static function (int $task, array $result) use ($add, $onProgress): void {
                $add($result['counts'] ?? []);
                $onProgress('part', $task);
            });
        }

        $onProgress('footer', null);
        $add($this->loadFile($directory.'/'.$config->footerFile(), false));

        if ($fast) {
            $onProgress('restore-indexes', null);
            $this->restoreIndexes($directory);
        }

        $onProgress('vacuum', null);
        $this->connection->executeStatement('VACUUM (ANALYZE)');

        return $counts;
    }

    /**
     * Loads one file of a dump in a transaction.
     *
     * @param bool $replica skips the foreign key checks: for the parts of a fast import only,
     *                      whose rows are consistent by construction
     *
     * @return array<string, int> rows loaded, by table
     */
    public function loadFile(string $path, bool $replica): array
    {
        $pdo = $this->connection->getNativeConnection();
        if (!$pdo instanceof \PDO) {
            throw new \RuntimeException('The import needs the PDO driver of PostgreSQL');
        }

        $counts = [];
        $pdo->beginTransaction();
        try {
            if ($replica) {
                $pdo->exec('SET LOCAL session_replication_role = replica');
            }
            // Committing each file is durable enough: an interrupted import starts over
            $pdo->exec('SET LOCAL synchronous_commit = off');

            DumpReader::read(
                $path,
                static function (string $table, string $quotedColumns, string $lines) use ($pdo, &$counts): void {
                    $rows = explode("\n", rtrim($lines, "\n"));
                    $done = $pdo instanceof \Pdo\Pgsql
                        ? $pdo->copyFromArray('"'.$table.'"', $rows, "\t", '\\\\N', $quotedColumns)
                        : $pdo->pgsqlCopyFromArray('"'.$table.'"', $rows, "\t", '\\\\N', $quotedColumns);
                    if (!$done) {
                        throw new \RuntimeException(sprintf('COPY into "%s" failed', $table));
                    }
                    $counts[$table] = ($counts[$table] ?? 0) + count($rows);
                },
                static function (string $sql) use ($pdo): void {
                    // ANALYZE is run once, by the import itself
                    if ('ANALYZE;' !== $sql) {
                        $pdo->exec($sql);
                    }
                },
            );
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new \RuntimeException(sprintf('Cannot load "%s": %s', basename($path), $e->getMessage()), 0, $e);
        }

        return $counts;
    }

    /**
     * Recreates the indexes a fast import dropped. Also the way out of an import that was interrupted.
     *
     * @return int number of indexes created
     */
    public function restoreIndexes(string $directory): int
    {
        $journal = $directory.'/'.self::INDEX_JOURNAL;
        if (!is_file($journal)) {
            return 0;
        }

        $created = 0;
        foreach (array_filter(explode("\n", (string) file_get_contents($journal))) as $statement) {
            $this->connection->executeStatement(preg_replace('/^CREATE (UNIQUE )?INDEX /', 'CREATE $1INDEX IF NOT EXISTS ', $statement));
            ++$created;
        }
        unlink($journal);

        return $created;
    }

    private function truncate(): void
    {
        $existing = array_keys($this->databaseColumns());
        $tables = array_values(array_diff($existing, ['doctrine_migration_versions']));
        if ([] === $tables) {
            return;
        }

        // One statement for all the tables: the foreign keys between them need no CASCADE
        $this->connection->executeStatement('TRUNCATE TABLE "'.implode('", "', $tables).'" RESTART IDENTITY');
    }

    /**
     * Drops the secondary indexes of the tables growing with the assets, after writing how to
     * recreate them. Indexes backing a constraint (primary keys, unique constraints) stay.
     */
    private function dropIndexes(string $directory): void
    {
        $journal = $directory.'/'.self::INDEX_JOURNAL;
        if (is_file($journal)) {
            // A previous import was interrupted: its journal still describes the full set
            $this->restoreIndexes($directory);
        }

        $indexes = $this->connection->fetchAllAssociative(
            'SELECT i.indexrelid::regclass::text AS name, pg_get_indexdef(i.indexrelid) AS definition'
            .' FROM pg_index i JOIN pg_class t ON t.oid = i.indrelid JOIN pg_namespace n ON n.oid = t.relnamespace'
            .' WHERE n.nspname = current_schema() AND t.relname IN (\''.implode("', '", DatasetSchema::HOT_TABLES).'\')'
            .' AND NOT i.indisprimary AND NOT EXISTS (SELECT 1 FROM pg_constraint c WHERE c.conindid = i.indexrelid)'
            .' ORDER BY 1'
        );
        if ([] === $indexes) {
            return;
        }

        file_put_contents($journal, implode("\n", array_column($indexes, 'definition'))."\n");
        foreach ($indexes as $index) {
            $this->connection->executeStatement('DROP INDEX '.$index['name']);
        }
    }

    private function canDisableTriggers(): bool
    {
        return (bool) $this->connection->fetchOne('SELECT rolsuper FROM pg_roles WHERE rolname = current_user');
    }

    /**
     * @return array<string, list<string>> columns of the tables of the current schema
     */
    private function databaseColumns(): array
    {
        $columns = [];
        foreach ($this->connection->fetchAllAssociative(
            'SELECT c.table_name, c.column_name FROM information_schema.columns c'
            .' JOIN information_schema.tables t ON t.table_schema = c.table_schema AND t.table_name = c.table_name'
            .' WHERE c.table_schema = current_schema() AND t.table_type = \'BASE TABLE\''
            .' ORDER BY c.table_name, c.ordinal_position'
        ) as $row) {
            $columns[$row['table_name']][] = $row['column_name'];
        }

        return $columns;
    }
}
