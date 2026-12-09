<?php

declare(strict_types=1);

namespace App\Consumer\Handler\RemoteInbox;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;
use App\Consumer\WorkerQueue;

/**
 * Sent once, when an import of a remote inbox ends (see AssetImportProgress).
 */
#[MessengerMessage(WorkerQueue::P2)]
final readonly class FinalizeRemoteInboxImport
{
    public function __construct(
        public string $importId,
    ) {
    }
}
