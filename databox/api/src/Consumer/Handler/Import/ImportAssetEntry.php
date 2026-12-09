<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Import;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;
use Alchemy\MessengerBundle\Message\RetryCountSupportInterface;
use App\Consumer\WorkerQueue;
use App\Service\Import\ImportEntryNormalizer;

/**
 * Creates the asset of one entry of an asset import
 * (queue choice: doc/tech/Databox/workers.md). The retry count lets the transient errors of a
 * remote inbox transfer be retried by Messenger before the entry fails.
 *
 * @phpstan-import-type ImportEntry from ImportEntryNormalizer
 */
#[MessengerMessage(WorkerQueue::BULK)]
final readonly class ImportAssetEntry implements RetryCountSupportInterface
{
    /**
     * @param ImportEntry $entry        the normalized entry
     * @param string|null $collectionId the collection resolved from the "path" of the entry
     */
    public function __construct(
        public string $importId,
        public int $line,
        public array $entry,
        public ?string $collectionId = null,
    ) {
    }
}
