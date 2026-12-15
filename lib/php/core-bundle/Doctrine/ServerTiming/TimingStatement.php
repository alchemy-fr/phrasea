<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Doctrine\ServerTiming;

use Doctrine\DBAL\Driver\Middleware\AbstractStatementMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

/**
 * @internal
 */
final class TimingStatement extends AbstractStatementMiddleware
{
    public function __construct(Statement $statement, private readonly QueryTimer $timer)
    {
        parent::__construct($statement);
    }

    public function execute(): Result
    {
        return $this->timer->time(fn (): Result => parent::execute());
    }
}
