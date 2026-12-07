<?php

declare(strict_types=1);

namespace Alchemy\TestBundle\Doctrine\Middleware;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\AbstractSQLiteDriver\Middleware\EnableForeignKeys;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/**
 * The tests run on a throwaway SQLite file: no fsync and a journal kept in
 * memory, since nothing has to survive a crash.
 *
 * SQLite ignores foreign keys, and so their ON DELETE CASCADE, unless asked
 * otherwise: without $foreignKeys, what PostgreSQL cascades is left behind
 * (the ORM leaves those deletions to the database).
 */
final readonly class SqliteTestMiddleware implements Middleware
{
    public function __construct(
        private bool $foreignKeys = false,
    ) {
    }

    public function wrap(Driver $driver): Driver
    {
        if ($this->foreignKeys) {
            $driver = new EnableForeignKeys()->wrap($driver);
        }

        return new class($driver) extends AbstractDriverMiddleware {
            public function connect(#[\SensitiveParameter] array $params): Connection
            {
                $connection = parent::connect($params);
                $connection->exec('PRAGMA synchronous = OFF');
                $connection->exec('PRAGMA journal_mode = MEMORY');

                return $connection;
            }
        };
    }
}
