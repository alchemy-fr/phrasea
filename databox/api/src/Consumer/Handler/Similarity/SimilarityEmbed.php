<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Similarity;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;

#[MessengerMessage('heavy')]
final readonly class SimilarityEmbed
{
    public function __construct(
        private string $assetId,
        private string $renditionName,
        private bool $force = false,
    ) {
    }

    public function getAssetId(): string
    {
        return $this->assetId;
    }

    public function getRenditionName(): string
    {
        return $this->renditionName;
    }

    public function isForce(): bool
    {
        return $this->force;
    }
}
