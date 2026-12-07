<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Search;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;

#[MessengerMessage('task')]
final readonly class ESPopulate
{
    public function __construct(
        /**
         * Logical FOS Elastica index name (e.g. "asset") or null to populate every index.
         */
        public ?string $index = null,
        /**
         * Switch the alias to the new index before filling it (fos:elastica:populate --switch-first).
         */
        public bool $switchFirst = false,
    ) {
    }
}
