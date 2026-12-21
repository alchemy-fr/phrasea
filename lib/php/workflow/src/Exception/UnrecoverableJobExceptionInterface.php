<?php

declare(strict_types=1);

namespace Alchemy\Workflow\Exception;

/**
 * Thrown by an action whose error is final: the job fails without any new attempt.
 */
interface UnrecoverableJobExceptionInterface extends \Throwable
{
}
