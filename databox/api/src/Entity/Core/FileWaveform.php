<?php

declare(strict_types=1);

namespace App\Entity\Core;

use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use Alchemy\CoreBundle\Entity\Traits\CreatedAtTrait;
use App\Repository\Core\FileWaveformRepository;
use App\Service\Waveform\Waveform;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * The waveform of an audio file, computed by the rendition jobs (see FileWaveformManager),
 * drawn by the players without downloading the file. Kept apart from the File row so that
 * listing files never loads it.
 */
#[ORM\Entity(repositoryClass: FileWaveformRepository::class)]
class FileWaveform extends AbstractUuidEntity
{
    use CreatedAtTrait;

    /**
     * Format of the peaks, raised when the way they are computed changes.
     */
    final public const int VERSION = 1;

    #[ORM\OneToOne(targetEntity: File::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private File $file;

    /**
     * In seconds.
     */
    #[ORM\Column(type: Types::FLOAT)]
    private float $duration;

    /**
     * The highest absolute sample of each slice of the sound, in [0, 1].
     *
     * @var float[]
     */
    #[ORM\Column(type: Types::JSON)]
    private array $peaks;

    #[ORM\Column(type: Types::SMALLINT)]
    private int $version = self::VERSION;

    public function __construct(File $file, Waveform $waveform)
    {
        parent::__construct();
        $this->file = $file;
        $this->setWaveform($waveform);
    }

    public function getFile(): File
    {
        return $this->file;
    }

    public function setWaveform(Waveform $waveform): void
    {
        $this->duration = $waveform->duration;
        $this->peaks = $waveform->peaks;
        $this->version = self::VERSION;
    }

    public function getDuration(): float
    {
        return $this->duration;
    }

    /**
     * @return float[]
     */
    public function getPeaks(): array
    {
        return $this->peaks;
    }

    public function getVersion(): int
    {
        return $this->version;
    }

    /**
     * @return array{duration: float, peaks: float[]}
     */
    public function toArray(): array
    {
        return new Waveform($this->duration, $this->peaks)->toArray();
    }
}
