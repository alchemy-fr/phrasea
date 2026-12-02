<?php

declare(strict_types=1);

namespace App\Doctrine\Middleware;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\AbstractSQLiteDriver\Middleware\EnableForeignKeys;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use Symfony\Component\DependencyInjection\Attribute\When;

/**
 * The tests run on SQLite, which ignores foreign keys, and so their ON DELETE
 * CASCADE, unless asked otherwise: without it, what PostgreSQL cascades is left
 * behind (the ORM leaves those deletions to the database).
 *
 * The database is a throwaway file: no fsync and a journal kept in memory,
 * since nothing has to survive a crash.
 */
#[When(env: 'test')]
#[AsMiddleware(connections: ['default'])]
final readonly class SqliteTestMiddleware implements Middleware
{
    public function wrap(Driver $driver): Driver
    {
        return new class(new EnableForeignKeys()->wrap($driver)) extends AbstractDriverMiddleware {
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
