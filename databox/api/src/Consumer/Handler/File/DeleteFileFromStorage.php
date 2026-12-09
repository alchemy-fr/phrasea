<?php

declare(strict_types=1);

namespace App\Consumer\Handler\File;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;

#[MessengerMessage('p2')]
final readonly class DeleteFileFromStorage
{
    /**
     * @param string[] $paths
     */
    public function __construct(
        private array $paths,
    ) {
    }

    /**
     * @return string[]
     */
    public function getPaths(): array
    {
        return $this->paths;
    }
}
