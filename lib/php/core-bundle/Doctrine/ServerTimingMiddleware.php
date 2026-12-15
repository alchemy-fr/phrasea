<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Doctrine;

use Alchemy\CoreBundle\Doctrine\ServerTiming\QueryTimer;
use Alchemy\CoreBundle\Doctrine\ServerTiming\TimingDriver;
use Alchemy\CoreBundle\Listener\ServerTimingCollector;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsMiddleware;
use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Middleware;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Adds the SQL queries of every Doctrine connection (their time and number) to the Server-Timing
 * of the main HTTP request, with SERVER_TIMING_ENABLED and SERVER_TIMING_DB_ENABLED.
 *
 * What is timed is the execution of a query by the driver, the wait for the server included:
 * Connection::query(), Connection::exec() and Statement::execute(), not prepare() alone nor the
 * reading of the rows in PHP. A query that fails is counted too.
 *
 * Without both variables the driver is left unwrapped: no cost at all.
 */
#[AsMiddleware]
final readonly class ServerTimingMiddleware implements Middleware
{
    public const string NAME = 'db';

    public function __construct(
        private ServerTimingCollector $collector,
        #[Autowire('%env(bool:SERVER_TIMING_ENABLED)%')]
        private bool $enabled,
        #[Autowire('%env(bool:SERVER_TIMING_DB_ENABLED)%')]
        private bool $dbEnabled,
    ) {
    }

    public function wrap(Driver $driver): Driver
    {
        if (!$this->enabled || !$this->dbEnabled) {
            return $driver;
        }

        return new TimingDriver($driver, new QueryTimer($this->collector, self::NAME));
    }
}
