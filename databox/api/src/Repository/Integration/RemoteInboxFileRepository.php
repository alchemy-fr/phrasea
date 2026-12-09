<?php

declare(strict_types=1);

namespace App\Repository\Integration;

use App\Entity\Integration\RemoteInboxFile;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RemoteInboxFile>
 */
class RemoteInboxFileRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
    ) {
        parent::__construct($registry, RemoteInboxFile::class);
    }

    /**
     * @return array<string, RemoteInboxFile> by path
     */
    public function findByIntegration(string $integrationId): array
    {
        $files = [];
        foreach ($this->findBy(['integration' => $integrationId]) as $file) {
            $files[$file->getPath()] = $file;
        }

        return $files;
    }

    public function findOneByPath(string $integrationId, string $path): ?RemoteInboxFile
    {
        return $this->findOneBy(['integration' => $integrationId, 'path' => $path]);
    }

    /**
     * @return list<RemoteInboxFile>
     */
    public function findByImport(string $importId): array
    {
        return $this->findBy(['import' => $importId]);
    }
}
