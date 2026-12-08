<?php

declare(strict_types=1);

namespace App\Service\Waveform;

use Alchemy\RenditionFactory\Transformer\Video\FFMpeg\RestrictedProcessBuilderFactory;
use Alchemy\RenditionFactory\Transformer\Video\FFMpegHelper;
use FFMpeg\FFProbe;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Computes the waveform of a sound with ffmpeg: PEAK_COUNT peaks, each one the highest absolute
 * sample of its slice of the first audio stream (downmixed to mono), in [0, 1].
 *
 * The decoded samples are read as a stream, never held in memory: a sound of several hours
 * takes as little memory as a short one.
 */
final readonly class WaveformComputer
{
    final public const int PEAK_COUNT = 2000;

    /**
     * Enough for display peaks: 3 hours make ~43 M samples.
     */
    final public const int SAMPLE_RATE = 4000;

    /**
     * Slice of the samples when the duration is unknown (0.1 s), the peaks being merged
     * down to PEAK_COUNT at the end.
     */
    private const int FALLBACK_SLICE_SIZE = self::SAMPLE_RATE / 10;

    /**
     * Samples unpacked at once.
     */
    private const int UNPACK_SIZE = 65536;

    private const int MAX_ERROR_LENGTH = 2000;

    public function __construct(
        #[Autowire('%env(int:DATABOX_MAX_RENDITION_BUILD_TIME)%')]
        private int $timeout,
    ) {
    }

    /**
     * @return Waveform|null null when the file has no decodable sound
     *
     * @throws \Symfony\Component\Process\Exception\ProcessTimedOutException
     */
    public function compute(string $path): ?Waveform
    {
        $duration = $this->probeDuration($path);
        $sliceSize = null !== $duration
            ? max(1, (int) ceil($duration * self::SAMPLE_RATE / self::PEAK_COUNT))
            : self::FALLBACK_SLICE_SIZE;
        $sliceBytes = $sliceSize * 2;

        $process = new Process([
            new ExecutableFinder()->find('ffmpeg', 'ffmpeg'),
            '-nostdin',
            '-v', 'error',
            // Local files only: a forged input could make ffmpeg read from the network
            RestrictedProcessBuilderFactory::PROTOCOL_WHITELIST_OPTION, RestrictedProcessBuilderFactory::ALLOWED_PROTOCOLS,
            '-i', $path,
            '-map', '0:a:0',
            '-ac', '1',
            '-ar', (string) self::SAMPLE_RATE,
            '-f', 's16le',
            'pipe:1',
        ], timeout: $this->timeout);
        $process->start();

        $peaks = [];
        $sampleCount = 0;
        $buffer = '';
        $errors = '';
        foreach ($process->getIterator() as $type => $data) {
            if (Process::ERR === $type) {
                if (strlen($errors) < self::MAX_ERROR_LENGTH) {
                    $errors .= $data;
                }
                continue;
            }

            $buffer .= $data;
            $length = strlen($buffer);
            $offset = 0;
            while ($length - $offset >= $sliceBytes) {
                $peaks[] = self::peak(substr($buffer, $offset, $sliceBytes));
                $offset += $sliceBytes;
                $sampleCount += $sliceSize;
            }
            $buffer = substr($buffer, $offset);
        }
        $process->wait();

        if (!$process->isSuccessful()) {
            // No audio stream, or not a media file
            return null;
        }

        $rest = strlen($buffer) - strlen($buffer) % 2;
        if ($rest > 0) {
            $peaks[] = self::peak(substr($buffer, 0, $rest));
            $sampleCount += intdiv($rest, 2);
        }
        if (0 === $sampleCount) {
            return null;
        }

        return new Waveform(
            round($sampleCount / self::SAMPLE_RATE, 3),
            array_map(
                static fn (int $peak): float => round($peak / 32768, 3),
                self::reduce($peaks, self::PEAK_COUNT),
            ),
        );
    }

    private function probeDuration(string $path): ?float
    {
        try {
            $duration = FFMpegHelper::restrictProbe(FFProbe::create())->format($path)->get('duration');
        } catch (\Throwable) {
            // ffmpeg tells whether the file has a sound
            return null;
        }

        return is_numeric($duration) && $duration > 0 ? (float) $duration : null;
    }

    /**
     * The highest absolute value of signed 16-bit samples in the byte order of the machine:
     * little-endian, as decoded by ffmpeg (s16le), on every supported platform.
     */
    private static function peak(string $bytes): int
    {
        $peak = 0;
        foreach (str_split($bytes, self::UNPACK_SIZE * 2) as $chunk) {
            /** @var int[] $samples */
            $samples = unpack('s*', $chunk);
            $peak = max($peak, max($samples), -min($samples));
        }

        return $peak;
    }

    /**
     * Merges consecutive peaks down to $count of them: the duration given by the file can be
     * shorter than the decoded sound, or unknown.
     *
     * @param int[] $peaks
     *
     * @return int[]
     */
    private static function reduce(array $peaks, int $count): array
    {
        $total = count($peaks);
        if ($total <= $count) {
            return $peaks;
        }

        $reduced = [];
        for ($i = 0; $i < $count; ++$i) {
            $start = intdiv($i * $total, $count);
            $reduced[] = max(array_slice($peaks, $start, intdiv(($i + 1) * $total, $count) - $start));
        }

        return $reduced;
    }
}
