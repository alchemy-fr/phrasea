<?php

namespace App\Repository;

use App\Entity\Target;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\Persistence\ManagerRegistry;

/**
 * The delivery errors are counted in SQL: several workers send commits to the same target at once, and each would
 * overwrite the count of the others with the one of the entity it loaded. A loaded Target is to refresh afterwards.
 *
 * @extends ServiceEntityRepository<Target>
 */
class TargetRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
    ) {
        parent::__construct($registry, Target::class);
    }

    public function incrementDeliveryErrorCount(string $id): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->update(Target::class, 't')
            ->set('t.deliveryErrorCount', 't.deliveryErrorCount + 1')
            ->andWhere('t.id = :id')
            ->setParameter('id', $id)
            ->getQuery()
            ->execute();
    }

    public function resetDeliveryErrorCount(string $id): void
    {
        $this->getEntityManager()->createQueryBuilder()
            ->update(Target::class, 't')
            ->set('t.deliveryErrorCount', '0')
            ->andWhere('t.id = :id')
            ->andWhere('t.deliveryErrorCount <> 0')
            ->setParameter('id', $id)
            ->getQuery()
            ->execute();
    }

    /**
     * Disables the target once it counts $maxErrors delivery errors.
     *
     * @return bool whether this call disabled it: false when it stays enabled, or was disabled already
     */
    public function disableOnDeliveryErrors(string $id, int $maxErrors): bool
    {
        return 1 === (int) $this->getEntityManager()->createQueryBuilder()
            ->update(Target::class, 't')
            ->set('t.enabled', ':disabled')
            ->set('t.disabledByErrorsAt', ':now')
            ->andWhere('t.id = :id')
            ->andWhere('t.enabled = :enabled')
            ->andWhere('t.deliveryErrorCount >= :maxErrors')
            ->setParameter('disabled', false, Types::BOOLEAN)
            ->setParameter('enabled', true, Types::BOOLEAN)
            ->setParameter('now', new \DateTimeImmutable(), Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $id)
            ->setParameter('maxErrors', $maxErrors)
            ->getQuery()
            ->execute();
    }
}
