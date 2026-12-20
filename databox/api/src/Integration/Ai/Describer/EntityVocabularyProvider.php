<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer;

use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\EntityList;
use App\Repository\Core\AttributeEntityRepository;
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
        private readonly AttributeEntityRepository $attributeEntityRepository,
        private readonly LoggerInterface $logger,
    ) {
    }

    /**
     * Loads the terms the attribute may hold: one approved term more than EntityVocabulary::MAX_TERMS
     * at most, to detect an overflowing list.
     *
     * @param bool                     $createEntities whether the integration may add terms to the lists allowing it
     * @param AttributeDefinition|null $definition     the attribute receiving the terms: the ones out of its hierarchy depths are left out
     */
    public function load(EntityList $list, string $language, bool $createEntities, ?AttributeDefinition $definition = null): EntityVocabulary
    {
        $approved = $this->findEntities($list, AttributeEntity::STATUS_APPROVED, EntityVocabulary::MAX_TERMS + 1, $definition);
        if ($list->isHierarchy()) {
            $this->attributeEntityRepository->preloadAncestors($approved);
        }

        return new EntityVocabulary(
            $list,
            $language,
            $approved,
            $this->findEntities($list, AttributeEntity::STATUS_PENDING, self::MAX_PENDING, $definition),
            // A new term is created at the top level
            $createEntities && $list->isAllowNewValues() && (null === $definition || $definition->acceptsHierarchyDepth(0)),
            $definition,
        );
    }

    /**
     * The given terms only, in this order; no other one may be added.
     *
     * @param string[] $ids
     */
    public function loadTerms(EntityList $list, string $language, AttributeDefinition $definition, array $ids): EntityVocabulary
    {
        $byId = [];
        foreach ($this->attributeEntityRepository->findBy(['id' => $ids, 'list' => $list->getId()]) as $entity) {
            $byId[$entity->getId()] = $entity;
        }
        $entities = array_values(array_filter(array_map(static fn (string $id): ?AttributeEntity => $byId[$id] ?? null, $ids)));
        if ($list->isHierarchy()) {
            $this->attributeEntityRepository->preloadAncestors($entities);
        }

        return new EntityVocabulary($list, $language, $entities, [], false, $definition);
    }

    /**
     * Number of approved terms the attribute may hold.
     */
    public function countTerms(EntityList $list, AttributeDefinition $definition): int
    {
        return (int) $this->attributeEntityRepository
            ->createValuesQueryBuilder($list->getId(), AttributeEntity::STATUS_APPROVED, $definition)
            ->select('COUNT(e.id)')
            ->getQuery()
            ->getSingleScalarResult();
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
        if ($vocabulary->isPath($value)) {
            // Created at the top level, it would not be where the model meant it to be
            $this->logger->info(sprintf('AI describer: the path "%s" designates no single term of the entity list "%s"', $value, $vocabulary->getList()->getName()));

            return null;
        }

        $list = $vocabulary->getList();
        // The terms added meanwhile (by another job or user), rejected, or that the attribute does not accept
        /** @var AttributeEntity[] $existing */
        $existing = $this->em->createQueryBuilder()
            ->select('e')
            ->from(AttributeEntity::class, 'e')
            ->andWhere('e.list = :list')
            ->andWhere('LOWER(e.value) = LOWER(:value)')
            ->setParameter('list', $list->getId())
            ->setParameter('value', $value)
            ->getQuery()
            ->getResult();
        $usable = array_values(array_filter(
            $existing,
            static fn (AttributeEntity $e): bool => AttributeEntity::STATUS_REJECTED !== $e->getStatus() && $vocabulary->accepts($e),
        ));
        if (count($usable) > 1) {
            // Homonyms of several branches of a hierarchy: the model did not say which one
            $this->logger->info(sprintf('AI describer: the term "%s" designates several terms of the entity list "%s"', $value, $list->getName()));

            return null;
        }
        $entity = $usable[0] ?? null;
        if (null === $entity && [] !== $existing) {
            $this->logger->info(sprintf('AI describer: the term "%s" of the entity list "%s" is rejected or not accepted by the attribute', $value, $list->getName()));

            return null;
        }

        if (null === $entity) {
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
    private function findEntities(EntityList $list, int $status, int $limit, ?AttributeDefinition $definition): array
    {
        return $this->attributeEntityRepository
            ->createValuesQueryBuilder($list->getId(), $status, $definition)
            ->addOrderBy('e.position', 'ASC')
            ->addOrderBy('e.value', 'ASC')
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }
}
