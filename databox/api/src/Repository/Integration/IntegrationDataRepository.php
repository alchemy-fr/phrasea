<?php

declare(strict_types=1);

namespace App\Repository\Integration;

use App\Entity\Integration\IntegrationData;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<IntegrationData>
 */
class IntegrationDataRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
    ) {
        parent::__construct($registry, IntegrationData::class);
    }

    /**
     * The data of this name the integrations of a type store about some objects, the latest first.
     *
     * @param string   $integration the name of the integration type, e.g. "phrasea.expose"
     * @param string   $objectType  the key of the objects in the object mapping
     * @param string[] $objectIds
     *
     * @return IntegrationData[]
     */
    public function findOfObjects(string $integration, string $objectType, array $objectIds, string $name): array
    {
        if ([] === $objectIds) {
            return [];
        }

        return $this->createQueryBuilder('t')
            ->select('t', 'i')
            ->innerJoin('t.integration', 'i')
            ->andWhere('i.integration = :integration')
            ->andWhere('t.objectType = :objectType')
            ->andWhere('t.objectId IN (:objectIds)')
            ->andWhere('t.name = :name')
            ->setParameter('integration', $integration)
            ->setParameter('objectType', $objectType)
            ->setParameter('objectIds', $objectIds)
            ->setParameter('name', $name)
            ->addOrderBy('t.createdAt', 'DESC')
            ->addOrderBy('t.id', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
