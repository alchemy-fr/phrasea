<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Asset;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;

#[MessengerMessage('p1')]
final readonly class AttributeChanged
{
    /**
     * @param string[] $attributes the IDs of the changed attribute definitions
     */
    public function __construct(
        private array $attributes,
        private string $assetId,
        private ?string $userId,
    ) {
    }

    /**
     * @return string[]
     */
    public function getAttributes(): array
    {
        return $this->attributes;
    }

    public function getAssetId(): string
    {
        return $this->assetId;
    }

    public function getUserId(): ?string
    {
        return $this->userId;
    }
}
