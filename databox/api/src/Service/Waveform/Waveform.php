<?php

declare(strict_types=1);

namespace App\Service\Waveform;

/**
 * The waveform of a sound, as computed by WaveformComputer.
 */
final readonly class Waveform
{
    /**
     * @param float   $duration in seconds
     * @param float[] $peaks    the highest absolute sample of each slice of the sound, in [0, 1]
     */
    public function __construct(
        public float $duration,
        public array $peaks,
    ) {
    }

    /**
     * @return array{duration: float, peaks: float[]}
     */
    public function toArray(): array
    {
        return [
            'duration' => $this->duration,
            'peaks' => $this->peaks,
        ];
    }
}
