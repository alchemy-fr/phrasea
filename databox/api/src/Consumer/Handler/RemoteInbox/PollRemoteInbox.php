<?php

declare(strict_types=1);

namespace App\Consumer\Handler\RemoteInbox;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;
use App\Consumer\WorkerQueue;

#[MessengerMessage(WorkerQueue::P2)]
final readonly class PollRemoteInbox
{
    /**
     * @param bool $retryFailed the failed files are taken again first
     */
    public function __construct(
        public string $integrationId,
        public bool $retryFailed = false,
    ) {
    }
}
