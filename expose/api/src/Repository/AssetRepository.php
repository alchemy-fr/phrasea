<?php

declare(strict_types=1);

namespace App\Repository;

use App\Entity\Asset;
use App\Entity\Publication;
use Doctrine\ORM\EntityRepository;

/**
 * @extends EntityRepository<Asset>
 */
class AssetRepository extends EntityRepository
{
    public function findBySlug(Publication $publication, string $assetSlug): ?Asset
    {
        return $this->createQueryBuilder('a')
            ->andWhere('a.publication = :p_id')
            ->andWhere('a.slug = :slug')
            ->setParameter('p_id', $publication->getId())
            ->setParameter('slug', $assetSlug)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult()
        ;
    }
}
