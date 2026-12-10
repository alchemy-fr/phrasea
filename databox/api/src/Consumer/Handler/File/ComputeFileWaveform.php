<?php

declare(strict_types=1);

namespace App\Consumer\Handler\File;

use Alchemy\MessengerBundle\Attribute\MessengerMessage;
use App\Consumer\WorkerQueue;

/**
 * Sent by app:file:compute-waveforms only: the rendition jobs compute the waveforms of the new files.
 */
#[MessengerMessage(WorkerQueue::HEAVY_LOW)]
final readonly class ComputeFileWaveform
{
    public function __construct(
        private string $fileId,
        private bool $force = false,
    ) {
    }

    public function getFileId(): string
    {
        return $this->fileId;
    }

    public function isForce(): bool
    {
        return $this->force;
    }
}
