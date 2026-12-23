<?php

declare(strict_types=1);

namespace App\Consumer\Handler;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;

/**
 * Notifies a target of the commits it still has to be notified of: the ones it refused, and the ones stored or
 * failed while it was disabled.
 */
#[MessengerMessage('p2')]
final readonly class ResendPendingCommits
{
    public function __construct(
        private string $targetId,
    ) {
    }

    public function getTargetId(): string
    {
        return $this->targetId;
    }
}
