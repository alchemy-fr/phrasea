<?php

declare(strict_types=1);

namespace App\Consumer\Handler\File;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;

#[MessengerMessage('p2')]
final readonly class DeleteFilesIfOrphan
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
