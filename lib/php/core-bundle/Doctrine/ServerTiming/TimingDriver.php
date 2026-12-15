<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Doctrine\ServerTiming;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection as DriverConnection;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;

/**
 * @internal
 */
final class TimingDriver extends AbstractDriverMiddleware
{
    public function __construct(Driver $driver, private readonly QueryTimer $timer)
    {
        parent::__construct($driver);
    }

    public function connect(#[\SensitiveParameter] array $params): DriverConnection
    {
        return new TimingConnection(parent::connect($params), $this->timer);
    }
}
