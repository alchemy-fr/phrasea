<?php

declare(strict_types=1);

namespace App\Consumer\Handler\File;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;

#[MessengerMessage('heavy')]
final readonly class ReevaluateFileAnalyses
{
    /**
     * @param string[] $fileIds
     */
    public function __construct(
        private array $fileIds,
    ) {
    }

    /**
     * @return string[]
     */
    public function getFileIds(): array
    {
        return $this->fileIds;
    }
}
