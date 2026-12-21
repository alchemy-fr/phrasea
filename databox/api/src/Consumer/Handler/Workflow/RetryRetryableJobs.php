<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Workflow;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;
use App\Consumer\WorkerQueue;

/**
 * Runs again the jobs whose last attempt failed with a transient error, in the workflows
 * of a workspace (of every workspace when null).
 */
#[MessengerMessage(WorkerQueue::P2)]
final readonly class RetryRetryableJobs
{
    public function __construct(
        public ?string $workspaceId = null,
    ) {
    }
}
