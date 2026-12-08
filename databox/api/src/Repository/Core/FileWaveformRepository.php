<?php

declare(strict_types=1);

namespace App\Repository\Core;

use App\Entity\Core\FileWaveform;
use App\Service\Waveform\Waveform;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\Uuid;

/**
 * @extends ServiceEntityRepository<FileWaveform>
 */
class FileWaveformRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FileWaveform::class);
    }

    public function findOneByFileId(string $fileId): ?FileWaveform
    {
        return $this->findOneBy(['file' => $fileId]);
    }

    /**
     * Whether the file has a waveform, without loading it.
     */
    public function hasWaveform(string $fileId): bool
    {
        return null !== $this->createQueryBuilder('w')
            ->select('1')
            ->andWhere('w.file = :file')
            ->setParameter('file', $fileId)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Stores the waveform of the file, replacing its former one, in a single statement: the
     * renditions sharing a file (the source picked as is) compute it at the same time, and a
     * duplicate insertion through the ORM would close the entity manager of the job.
     */
    public function save(string $fileId, Waveform $waveform): void
    {
        $this->getEntityManager()->getConnection()->executeStatement(
            'INSERT INTO file_waveform (id, file_id, duration, peaks, version, created_at)'
            .' VALUES (:id, :file, :duration, :peaks, :version, :createdAt)'
            .' ON CONFLICT (file_id) DO UPDATE SET duration = EXCLUDED.duration, peaks = EXCLUDED.peaks, version = EXCLUDED.version',
            [
                'id' => Uuid::uuid4()->toString(),
                'file' => $fileId,
                'duration' => $waveform->duration,
                'peaks' => $waveform->peaks,
                'version' => FileWaveform::VERSION,
                'createdAt' => new \DateTimeImmutable(),
            ],
            [
                'peaks' => Types::JSON,
                'createdAt' => Types::DATETIME_IMMUTABLE,
            ],
        );
    }

    public function deleteByFileId(string $fileId): void
    {
        $this->getEntityManager()->getConnection()->delete('file_waveform', ['file_id' => $fileId]);
    }
}
