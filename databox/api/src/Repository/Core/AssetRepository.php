<?php

declare(strict_types=1);

namespace App\Repository\Core;

use App\Entity\Core\Asset;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\AbstractQuery;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Ramsey\Uuid\Doctrine\UuidType;

/**
 * @extends ServiceEntityRepository<Asset>
 */
class AssetRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
    ) {
        parent::__construct($registry, Asset::class);
    }

    /**
     * @return Asset[]
     */
    public function getCollectionAssets(string $collectionId): array
    {
        return $this
            ->createQueryBuilder('a')
            ->innerJoin('a.collections', 'ac')
            ->andWhere('ac.collection = :c')
            ->setParameter('c', $collectionId)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return Asset[]
     */
    public function getCollectionAssetIdsIterator(string $collectionId): iterable
    {
        return $this
            ->createQueryBuilder('a')
            ->distinct()
            ->select('a.id')
            ->innerJoin('a.collections', 'ac')
            ->andWhere('ac.collection = :c')
            ->setParameter('c', $collectionId)
            ->getQuery()
            ->toIterable();
    }

    /**
     * @param string[] $keys
     *
     * @return iterable<Asset>
     */
    public function findByKeys(array $keys, string $workspaceId): iterable
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.workspace = :ws')
            ->setParameter('ws', $workspaceId)
            ->andWhere('t.key IN (:keys)')
            ->setParameter('keys', $keys)
            ->getQuery()
            ->toIterable();
    }

    /**
     * @param string[] $ids
     *
     * @return Asset[]
     */
    public function findByIds(array $ids): array
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }

    /**
     * @param string[] $fileIds
     *
     * @return Asset[]
     */
    public function findBySourceFileIds(array $fileIds): array
    {
        if (empty($fileIds)) {
            return [];
        }

        return $this->createQueryBuilder('t')
            ->andWhere('t.source IN (:fileIds)')
            ->setParameter('fileIds', $fileIds)
            ->getQuery()
            ->getResult();
    }

    /**
     * Stream the ids of every asset of a workspace without hydrating entities.
     *
     * @return iterable<string>
     */
    public function iterateIdsByWorkspace(string $workspaceId): iterable
    {
        $result = $this->createQueryBuilder('a')
            ->select('a.id AS assetId')
            ->andWhere('a.workspace = :ws')
            ->setParameter('ws', $workspaceId)
            ->getQuery()
            ->toIterable([], AbstractQuery::HYDRATE_SCALAR);

        foreach ($result as $row) {
            yield $row['assetId'];
        }
    }

    /**
     * Maintenance pass over every asset of a workspace, regardless of any user right
     * (like iterateIdsByWorkspace): the next asset in id order, created before the pass started.
     */
    public function findNextIdByWorkspace(string $workspaceId, ?string $afterId, \DateTimeImmutable $createdBefore): ?string
    {
        $queryBuilder = $this->createQueryBuilder('a')
            ->select('a.id')
            ->andWhere('a.workspace = :ws')
            ->andWhere('a.createdAt <= :createdBefore')
            ->setParameter('ws', $workspaceId)
            ->setParameter('createdBefore', $createdBefore, Types::DATETIME_IMMUTABLE)
            ->addOrderBy('a.id', 'ASC')
            ->setMaxResults(1);

        if (null !== $afterId) {
            $queryBuilder
                ->andWhere('a.id > :after')
                ->setParameter('after', $afterId, UuidType::NAME);
        }

        $id = $queryBuilder->getQuery()->getOneOrNullResult(AbstractQuery::HYDRATE_SINGLE_SCALAR);

        return null !== $id ? (string) $id : null;
    }

    /**
     * Maintenance pass over every asset of a workspace, regardless of any user right
     * (like iterateIdsByWorkspace): the assets created before the pass started.
     */
    public function countByWorkspace(string $workspaceId, \DateTimeImmutable $createdBefore): int
    {
        return (int) $this->createQueryBuilder('a')
            ->select('COUNT(a.id)')
            ->andWhere('a.workspace = :ws')
            ->andWhere('a.createdAt <= :createdBefore')
            ->setParameter('ws', $workspaceId)
            ->setParameter('createdBefore', $createdBefore, Types::DATETIME_IMMUTABLE)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function getESQueryBuilder(string $alias = 't'): QueryBuilder
    {
        return $this
            ->createQueryBuilder($alias)
            ->addOrderBy($alias.'.createdAt', 'DESC')
            ->addOrderBy($alias.'.id', 'ASC')
        ;
    }

    /**
     * Hydrates search results with every relation read by the asset output,
     * so a page of assets does not trigger one lazy-load query per asset.
     */
    public function createElasticaToModelQueryBuilder(string $alias = 't'): QueryBuilder
    {
        return $this
            ->createQueryBuilder($alias)
            ->select($alias.', f, w, ca, cac, rc, sc')
            ->leftJoin($alias.'.source', 'f')
            ->leftJoin($alias.'.workspace', 'w')
            ->leftJoin($alias.'.collections', 'ca')
            ->leftJoin('ca.collection', 'cac')
            ->leftJoin($alias.'.referenceCollection', 'rc')
            ->leftJoin($alias.'.storyCollection', 'sc')
        ;
    }
}
