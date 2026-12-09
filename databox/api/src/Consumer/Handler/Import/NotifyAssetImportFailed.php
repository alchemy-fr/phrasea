<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Import;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;
use App\Consumer\WorkerQueue;

/**
 * Sent once, when an import ends failed or with failed entries (see AssetImportProgress).
 */
#[MessengerMessage(WorkerQueue::P2)]
final readonly class NotifyAssetImportFailed
{
    public function __construct(
        public string $importId,
    ) {
    }
}
