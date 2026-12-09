<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Asset;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;

#[MessengerMessage('heavy')]
final readonly class AssetsDelete
{
    /**
     * @param string[] $ids
     * @param string[] $collections
     */
    public function __construct(
        private array $ids,
        private array $collections = [],
        private bool $hardDelete = false,
    ) {
    }

    /**
     * @return string[]
     */
    public function getIds(): array
    {
        return $this->ids;
    }

    /**
     * @return string[]
     */
    public function getCollections(): array
    {
        return $this->collections;
    }

    public function isHardDelete(): bool
    {
        return $this->hardDelete;
    }
}
