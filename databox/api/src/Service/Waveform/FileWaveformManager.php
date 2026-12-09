<?php

declare(strict_types=1);

namespace App\Service\Waveform;

use Alchemy\StorageBundle\Util\FileUtil;
use App\Entity\Core\File;
use App\Entity\Core\FileWaveform;
use App\Repository\Core\FileWaveformRepository;
use App\Service\Asset\FileFetcher;

/**
 * Computes and reads the waveforms of the audio files: each rendition job computes the one of
 * the file it builds (or picks, such as the source).
 */
final readonly class FileWaveformManager
{
    public function __construct(
        private FileWaveformRepository $repository,
        private FileFetcher $fileFetcher,
        private WaveformComputer $waveformComputer,
    ) {
    }

    /**
     * Whether a waveform is computed for the file: an audio file, imported, whose content and
     * analysis are not refused (see FileProcessingGuard), that the platform can read. A pending
     * analysis does not prevent it, as for the base renditions built before the analysis.
     */
    public function isComputable(File $file): bool
    {
        return self::isAudioFile($file) && $this->fileFetcher->isFetchable($file);
    }

    /**
     * Computes the waveform of the file, unless it has one ($force: computes it again). A file
     * which turns out to have no decodable sound is left without.
     *
     * @throws \Symfony\Component\Process\Exception\ProcessTimedOutException
     */
    public function compute(File $file, bool $force = false): void
    {
        if (!$this->isComputable($file)) {
            return;
        }

        if (!$force && $this->repository->hasWaveform($file->getId())) {
            return;
        }

        $waveform = $this->waveformComputer->compute($this->fileFetcher->getFile($file));
        if (null === $waveform) {
            $this->repository->deleteByFileId($file->getId());

            return;
        }

        $this->repository->save($file->getId(), $waveform);
    }

    /**
     * The waveform of the file, never served for a refused content or a failed analysis.
     */
    public function getWaveform(File $file): ?FileWaveform
    {
        if (!self::isAudioFile($file)) {
            return null;
        }

        return $this->repository->findOneByFileId($file->getId());
    }

    private static function isAudioFile(File $file): bool
    {
        return FileUtil::isAudioType($file->getType())
            && !$file->isImportPending()
            && $file->isAccepted();
    }
}
