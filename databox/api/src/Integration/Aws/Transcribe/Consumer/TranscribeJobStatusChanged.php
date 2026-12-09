<?php

declare(strict_types=1);

namespace App\Integration\Aws\Transcribe\Consumer;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;

#[MessengerMessage('p2')]
final readonly class TranscribeJobStatusChanged
{
    /**
     * @param array<string, mixed> $message
     */
    public function __construct(private string $integrationId, private array $message)
    {
    }

    public function getIntegrationId(): string
    {
        return $this->integrationId;
    }

    /**
     * @return array<string, mixed>
     */
    public function getMessage(): array
    {
        return $this->message;
    }
}
