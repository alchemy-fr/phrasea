<?php

declare(strict_types=1);

namespace App\Entity\Traits;

use App\Entity\Asset;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Serializer\Attribute\Groups;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * The waveform of an audio file, given by the client publishing it (Databox computes it): the
 * player draws it without downloading the file.
 */
trait WaveformTrait
{
    /**
     * @var array{duration: int|float, peaks: list<int|float>}|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    #[Groups([Asset::GROUP_WRITE])]
    #[Assert\Collection(
        fields: [
            // In seconds
            'duration' => [
                new Assert\NotNull(),
                new Assert\Type(['int', 'float']),
                new Assert\Positive(),
            ],
            // The highest absolute sample of each slice of the sound
            'peaks' => [
                new Assert\NotNull(),
                new Assert\Type('list'),
                new Assert\Count(max: 4000),
                new Assert\All([
                    new Assert\NotNull(),
                    new Assert\Type(['int', 'float']),
                    new Assert\Range(min: -1, max: 1),
                ]),
            ],
        ],
    )]
    private ?array $waveform = null;

    /**
     * @return array{duration: int|float, peaks: list<int|float>}|null
     */
    public function getWaveform(): ?array
    {
        return $this->waveform;
    }

    /**
     * @param array{duration: int|float, peaks: list<int|float>}|null $waveform
     */
    public function setWaveform(?array $waveform): void
    {
        $this->waveform = $waveform;
    }
}
