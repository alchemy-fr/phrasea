<?php

declare(strict_types=1);

namespace App\Consumer\Handler\File;

use App\Entity\Core\File;
use App\Service\Waveform\FileWaveformManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\Exception\UnrecoverableMessageHandlingException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;

/**
 * Computes the waveform of an audio file. A file which cannot be fetched (removed at the source,
 * storage unavailable) is left without.
 */
#[AsMessageHandler]
readonly class ComputeFileWaveformHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private FileWaveformManager $fileWaveformManager,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ComputeFileWaveform $message): void
    {
        $file = $this->em->find(File::class, $message->getFileId());
        if (!$file instanceof File) {
            return;
        }

        try {
            $this->fileWaveformManager->compute($file, $message->isForce());
        } catch (ProcessTimedOutException $e) {
            // It would take as long the next time
            throw new UnrecoverableMessageHandlingException($e->getMessage(), 0, $e);
        } catch (\Exception $e) {
            // Not essential: app:file:compute-waveforms has it computed later
            $this->logger->warning(sprintf('Waveform of file "%s" not computed: %s', $file->getId(), $e->getMessage()), [
                'exception' => $e,
            ]);
        }
    }
}
