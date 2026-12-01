<?php

declare(strict_types=1);

namespace App\Integration\Core\FaceRecognition\Message;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;
use Symfony\Component\Lock\Key;

#[MessengerMessage('heavy')]
final readonly class FaceRecognitionAnalyze
{
    /**
     * @param Key|null $lockKey the FaceDetectionLock of a detection requested by a user, released once handled
     */
    public function __construct(
        private string $assetId,
        private string $integrationId,
        private ?Key $lockKey = null,
    ) {
    }

    public function getAssetId(): string
    {
        return $this->assetId;
    }

    public function getIntegrationId(): string
    {
        return $this->integrationId;
    }

    public function getLockKey(): ?Key
    {
        return $this->lockKey;
    }
}
