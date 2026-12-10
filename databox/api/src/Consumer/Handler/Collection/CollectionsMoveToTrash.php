<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Collection;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;

#[MessengerMessage('heavy')]
final readonly class CollectionsMoveToTrash
{
    /**
     * @param string[] $ids
     */
    public function __construct(
        private array $ids,
    ) {
    }

    /**
     * @return string[]
     */
    public function getIds(): array
    {
        return $this->ids;
    }
}
