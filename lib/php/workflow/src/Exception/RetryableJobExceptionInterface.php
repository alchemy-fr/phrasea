<?php

declare(strict_types=1);

namespace Alchemy\Workflow\Exception;

/**
 * Thrown by an action whose error is transient: the job is attempted again.
 */
interface RetryableJobExceptionInterface extends \Throwable
{
}
