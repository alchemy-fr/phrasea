<?php

declare(strict_types=1);

namespace Alchemy\Workflow\Executor;

/**
 * Tells whether the error that failed a job is transient (the job is attempted again) or final.
 */
interface JobErrorClassifierInterface
{
    public function isRetryable(\Throwable $error): bool;
}
