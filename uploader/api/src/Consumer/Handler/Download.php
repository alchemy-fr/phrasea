<?php

namespace App\Consumer\Handler;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;

#[MessengerMessage('p2')]
final readonly class Download
{
    /**
     * @param array<string, mixed>|null $data
     * @param array<string, mixed>|null $formData
     */
    public function __construct(
        public string $url,
        public string $userId,
        public string $targetId,
        public string $locale,
        public ?array $data = null,
        public ?array $formData = null,
    ) {
    }
}
