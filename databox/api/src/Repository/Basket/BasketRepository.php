<?php

declare(strict_types=1);

namespace App\Repository\Basket;

use App\Entity\Basket\Basket;
use App\Entity\Basket\BasketAsset;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Basket>
 */
class BasketRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
    ) {
        parent::__construct($registry, Basket::class);
    }

    public function getESQueryBuilder(): QueryBuilder
    {
        return $this
            ->createQueryBuilder('t')
            ->addOrderBy('t.createdAt', 'DESC')
            ->addOrderBy('t.id', 'ASC');
    }

    /**
     * @param list<string> $itemIds
     */
    public function removeFromBasket(string $basketId, array $itemIds): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->delete()
            ->from(BasketAsset::class, 't')
            ->andWhere('t.basket = :bid')
            ->andWhere('t.id IN (:ids)')
            ->setParameter('bid', $basketId)
            ->setParameter('ids', $itemIds)
            ->getQuery()
            ->execute();
    }

    public function getMaxPosition(string $basketId): int
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('MAX(t.position) as m')
            ->from(BasketAsset::class, 't')
            ->andWhere('t.basket = :b')
            ->setParameter('b', $basketId)
            ->getQuery()
            ->getSingleScalarResult() ?? 0;
    }

    /**
     * The basket items of an asset, with their basket, the first added first. The same basket comes
     * back for each of its items on the asset.
     *
     * @return BasketAsset[]
     */
    public function getItemsOfAsset(string $assetId): array
    {
        return $this->getEntityManager()->createQueryBuilder()
            ->select('t', 'b')
            ->from(BasketAsset::class, 't')
            ->innerJoin('t.basket', 'b')
            ->andWhere('t.asset = :asset')
            ->setParameter('asset', $assetId)
            ->addOrderBy('t.createdAt', 'ASC')
            ->addOrderBy('t.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
