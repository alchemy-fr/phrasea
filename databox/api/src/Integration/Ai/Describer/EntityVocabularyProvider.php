<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer;

use App\Entity\Core\AttributeEntity;
use App\Entity\Core\EntityList;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

class EntityVocabularyProvider
{
    /**
     * Pending terms loaded to match the answered ones (no duplicate is created).
     */
    private const int MAX_PENDING = 5000;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Loads one approved term more than EntityVocabulary::MAX_TERMS at most, to detect an
     * overflowing list.
     *
     * @param bool $createEntities whether the integration may add terms to the lists allowing it
     */
    public function load(EntityList $list, string $language, bool $createEntities): EntityVocabulary
    {
        return new EntityVocabulary(
            $list,
            $language,
            $this->findEntities($list, AttributeEntity::STATUS_APPROVED, EntityVocabulary::MAX_TERMS + 1),
            $this->findEntities($list, AttributeEntity::STATUS_PENDING, self::MAX_PENDING),
            $createEntities && $list->isAllowNewValues(),
        );
    }

    /**
     * The entity matching the term or, when the vocabulary allows it, a new one: approved when the
     * list approves the new values, pending otherwise.
     */
    public function getOrCreate(EntityVocabulary $vocabulary, string $term): ?AttributeEntity
    {
        if (null !== $entity = $vocabulary->match($term)) {
            return $entity;
        }

        $value = trim(preg_replace('/\s+/u', ' ', $term) ?? $term);
        if ('' === $value || !$vocabulary->isAllowNew()) {
            $this->logger->info(sprintf('AI describer: term "%s" is not in the entity list "%s"', $value, $vocabulary->getList()->getName()));

            return null;
        }

        $list = $vocabulary->getList();
        // A term added meanwhile (by another job or user): the value is unique in the list
        $entity = $this->em->createQueryBuilder()
            ->select('e')
            ->from(AttributeEntity::class, 'e')
            ->andWhere('e.list = :list')
            ->andWhere('LOWER(e.value) = LOWER(:value)')
            ->setParameter('list', $list->getId())
            ->setParameter('value', $value)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
        if ($entity instanceof AttributeEntity && AttributeEntity::STATUS_REJECTED === $entity->getStatus()) {
            return null;
        }

        if (!$entity instanceof AttributeEntity) {
            $entity = new AttributeEntity();
            $entity->setList($list);
            $entity->setValue($value);
            $entity->setStatus($list->isApproveNewValues() ? AttributeEntity::STATUS_APPROVED : AttributeEntity::STATUS_PENDING);
            $this->em->persist($entity);
            $this->em->flush();
        }

        $vocabulary->add($entity);

        return $entity;
    }

    /**
     * @return AttributeEntity[]
     */
    private function findEntities(EntityList $list, int $status, int $limit): array
    {
        return $this->em->createQueryBuilder()
            ->select('e')
            ->from(AttributeEntity::class, 'e')
            ->andWhere('e.list = :list')
            ->andWhere('e.status = :status')
            ->setParameter('list', $list->getId())
            ->setParameter('status', $status)
            ->addOrderBy('e.position', 'ASC')
            ->addOrderBy('e.value', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
