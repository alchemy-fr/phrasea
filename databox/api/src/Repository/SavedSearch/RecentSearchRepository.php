<?php

declare(strict_types=1);

namespace App\Repository\SavedSearch;

use App\Entity\SavedSearch\RecentSearch;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RecentSearch>
 */
class RecentSearchRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RecentSearch::class);
    }

    public function findByHash(string $ownerId, string $hash): ?RecentSearch
    {
        return $this->findOneBy([
            'ownerId' => $ownerId,
            'hash' => $hash,
        ]);
    }

    /**
     * @return RecentSearch[] the most recently used first
     */
    public function findRecent(string $ownerId, int $limit): array
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.ownerId = :ownerId')
            ->setParameter('ownerId', $ownerId)
            ->addOrderBy('t.usedAt', 'DESC')
            ->addOrderBy('t.createdAt', 'DESC')
            ->addOrderBy('t.id', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    /**
     * Deletes the searches of the owner beyond the $keep most recently used ones.
     *
     * @return int the number of deleted searches
     */
    public function prune(string $ownerId, int $keep): int
    {
        $ids = $this->createQueryBuilder('t')
            ->select('t.id')
            ->andWhere('t.ownerId = :ownerId')
            ->setParameter('ownerId', $ownerId)
            ->addOrderBy('t.usedAt', 'DESC')
            ->addOrderBy('t.createdAt', 'DESC')
            ->addOrderBy('t.id', 'ASC')
            ->setFirstResult($keep)
            ->getQuery()
            ->getSingleColumnResult();

        if (empty($ids)) {
            return 0;
        }

        return $this->createQueryBuilder('t')
            ->delete()
            ->andWhere('t.id IN (:ids)')
            ->setParameter('ids', array_map(strval(...), $ids))
            ->getQuery()
            ->execute();
    }

    /**
     * @return int the number of deleted searches
     */
    public function clear(string $ownerId): int
    {
        return $this->createQueryBuilder('t')
            ->delete()
            ->andWhere('t.ownerId = :ownerId')
            ->setParameter('ownerId', $ownerId)
            ->getQuery()
            ->execute();
    }
}
