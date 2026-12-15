<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Doctrine\ServerTiming;

use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/**
 * @internal
 */
final class TimingConnection extends AbstractConnectionMiddleware
{
    public function __construct(DriverConnection $connection, private readonly QueryTimer $timer)
    {
        parent::__construct($connection);
    }

    public function prepare(string $sql): Statement
    {
        return new TimingStatement(parent::prepare($sql), $this->timer);
    }

    public function query(string $sql): Result
    {
        return $this->timer->time(fn (): Result => parent::query($sql));
    }

    public function exec(string $sql): int|string
    {
        return $this->timer->time(fn (): int|string => parent::exec($sql));
    }
}
