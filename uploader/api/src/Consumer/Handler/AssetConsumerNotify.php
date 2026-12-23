<?php

namespace App\Consumer\Handler;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;
use Alchemy\MessengerBundle\Message\RetryCountSupportInterface;

/**
 * Notify remote consumer that there is a new batch available. The retry count numbers the attempts in the delivery
 * errors of the target.
 */
#[MessengerMessage('p2')]
final readonly class AssetConsumerNotify implements RetryCountSupportInterface
{
    public function __construct(
        private string $id,
    ) {
    }

    public function getId(): string
    {
        return $this->id;
    }
}
