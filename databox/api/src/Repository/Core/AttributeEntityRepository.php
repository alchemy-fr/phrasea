<?php

declare(strict_types=1);

namespace App\Repository\Core;

use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\ParameterType;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<AttributeEntity>
 */
class AttributeEntityRepository extends ServiceEntityRepository
{
    /**
     * Depth bound of the recursive queries on the hierarchy.
     */
    private const int MAX_HIERARCHY_LEVELS = 100;

    private const int ID_CHUNK_SIZE = 10000;

    public function __construct(
        ManagerRegistry $registry,
    ) {
        parent::__construct($registry, AttributeEntity::class);
    }

    public function getESQueryBuilder(): QueryBuilder
    {
        return $this
            ->createQueryBuilder('t')
            ->addOrderBy('t.createdAt', 'DESC')
            ->addOrderBy('t.id', 'ASC')
        ;
    }

    /**
     * The entities of a list an attribute may hold: without the placeholders, within the hierarchy depths of the
     * definition when one is given.
     */
    public function createValuesQueryBuilder(string $listId, int $status, ?AttributeDefinition $definition = null): QueryBuilder
    {
        $queryBuilder = $this->createQueryBuilder('e')
            ->andWhere('e.list = :list')
            ->andWhere('e.status = :status')
            ->andWhere('e.placeholder = false')
            ->setParameter('list', $listId)
            ->setParameter('status', $status);

        if (null !== $min = $definition?->getEntityHierarchyDepthMin()) {
            $queryBuilder->andWhere('e.hierarchyDepth >= :minDepth')->setParameter('minDepth', $min);
        }
        if (null !== $max = $definition?->getEntityHierarchyDepthMax()) {
            $queryBuilder->andWhere('e.hierarchyDepth <= :maxDepth')->setParameter('maxDepth', $max);
        }

        return $queryBuilder;
    }

    /**
     * Loads the ancestors of the entities at once, for AttributeEntity::getPath() to walk them without a query each.
     *
     * @param AttributeEntity[] $entities
     */
    public function preloadAncestors(array $entities): void
    {
        $ids = array_map(static fn (AttributeEntity $entity): string => $entity->getId(), $entities);
        $ancestorIds = array_values(array_unique(array_merge(...array_values($this->getAncestorIds($ids)))));
        if ([] !== $ancestorIds) {
            $this->findBy(['id' => $ancestorIds]);
        }
    }

    /**
     * IDs of the entities below the given ones in the hierarchy (the given ones included when $includeSelf).
     *
     * @param string[] $ids
     *
     * @return string[]
     */
    public function getDescendantIds(array $ids, bool $includeSelf = true): array
    {
        $ids = array_values(array_unique($ids));
        $descendantIds = [];
        // The roots are bound by chunks: PostgreSQL takes at most 65535 parameters
        foreach (array_chunk($ids, self::ID_CHUNK_SIZE) as $chunk) {
            foreach ($this->getEntityManager()->getConnection()->fetchFirstColumn(
                'WITH RECURSIVE tree(id) AS (
                    SELECT id FROM attribute_entity WHERE id IN (:ids)
                    UNION
                    SELECT e.id FROM attribute_entity e INNER JOIN tree t ON e.parent_id = t.id
                )
                SELECT id FROM tree',
                ['ids' => $chunk],
                ['ids' => ArrayParameterType::STRING],
            ) as $id) {
                $descendantIds[(string) $id] = true;
            }
        }
        if (!$includeSelf) {
            foreach ($ids as $id) {
                unset($descendantIds[$id]);
            }
        }

        return array_map(strval(...), array_keys($descendantIds));
    }

    /**
     * @return string[]
     */
    public function getListEntityIds(string $listId): array
    {
        return array_map(strval(...), $this->getEntityManager()->getConnection()->fetchFirstColumn(
            'SELECT id FROM attribute_entity WHERE list_id = :list',
            ['list' => $listId],
        ));
    }

    /**
     * Ancestor IDs of each given entity, from its parent up to the root.
     *
     * @param string[] $ids
     *
     * @return array<string, string[]>
     */
    public function getAncestorIds(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'WITH RECURSIVE up(start_id, ancestor_id, level) AS (
                SELECT id, parent_id, 1 FROM attribute_entity WHERE id IN (:ids) AND parent_id IS NOT NULL
                UNION ALL
                SELECT up.start_id, e.parent_id, up.level + 1 FROM attribute_entity e INNER JOIN up ON e.id = up.ancestor_id
                WHERE e.parent_id IS NOT NULL AND up.level < 100
            )
            SELECT start_id, ancestor_id FROM up ORDER BY start_id, level',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::STRING],
        );

        $ancestors = array_fill_keys($ids, []);
        foreach ($rows as $row) {
            $ancestors[$row['start_id']][] = $row['ancestor_id'];
        }

        return $ancestors;
    }

    /**
     * The given entities in the order of their hierarchy: each one before its children, the siblings by position
     * (then value, as the tree shows those never moved).
     *
     * @param string[] $ids
     *
     * @return string[]
     */
    public function sortInHierarchyOrder(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        // The rank of each entity among its siblings, for the given entities and each of their ancestors
        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'WITH RECURSIVE ranked AS (
                SELECT id, parent_id, ROW_NUMBER() OVER (PARTITION BY list_id, parent_id ORDER BY position, value, id) AS sibling_rank
                FROM attribute_entity
                WHERE list_id IN (SELECT list_id FROM attribute_entity WHERE id IN (:ids))
            ), up(start_id, ancestor_id, sibling_rank, level) AS (
                SELECT id, parent_id, sibling_rank, 0 FROM ranked WHERE id IN (:ids)
                UNION ALL
                SELECT up.start_id, r.parent_id, r.sibling_rank, up.level + 1 FROM ranked r INNER JOIN up ON r.id = up.ancestor_id
                WHERE up.level < 100
            )
            SELECT start_id, sibling_rank, level, ancestor_id FROM up',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::STRING],
        );

        // The ranks from the root down: a key sorting each entity before its children
        $ranks = [];
        $rooted = [];
        foreach ($rows as $row) {
            $ranks[$row['start_id']][(int) $row['level']] = (int) $row['sibling_rank'];
            if (null === $row['ancestor_id']) {
                $rooted[$row['start_id']] = true;
            }
        }
        $keys = [];
        foreach ($ranks as $id => $levels) {
            if (isset($rooted[$id])) {
                krsort($levels);
                $keys[$id] = implode('/', array_map(fn (int $rank): string => sprintf('%010d', $rank), $levels));
            }
        }
        asort($keys, SORT_STRING);

        // An entity whose root was not reached comes last
        return array_values(array_unique(array_merge(array_map(strval(...), array_keys($keys)), $ids)));
    }

    /**
     * Sets the depth of the entity and shifts the depth of its whole subtree accordingly.
     */
    public function updateSubtreeDepth(string $id, int $depth): void
    {
        // The level bound stops the recursion on a cycle, which concurrent moves could create: the entities met
        // again keep the depth of their first visit
        $this->getEntityManager()->getConnection()->executeStatement(
            'WITH RECURSIVE tree(id, depth, level) AS (
                SELECT id, CAST(:depth AS INT), 0 FROM attribute_entity WHERE id = :id
                UNION
                SELECT e.id, t.depth + 1, t.level + 1 FROM attribute_entity e INNER JOIN tree t ON e.parent_id = t.id
                WHERE t.level < :maxLevel
            )
            UPDATE attribute_entity AS a SET hierarchy_depth = d.depth
            FROM (SELECT id, MIN(depth) AS depth FROM tree GROUP BY id) AS d WHERE a.id = d.id',
            ['id' => $id, 'depth' => $depth, 'maxLevel' => self::MAX_HIERARCHY_LEVELS],
            ['depth' => ParameterType::INTEGER, 'maxLevel' => ParameterType::INTEGER],
        );
    }

    /**
     * @param string[] $ids
     *
     * @return array<string, int>
     */
    public function countChildren(array $ids): array
    {
        if (empty($ids)) {
            return [];
        }

        $rows = $this->getEntityManager()->getConnection()->fetchAllKeyValue(
            'SELECT parent_id, COUNT(*) FROM attribute_entity WHERE parent_id IN (:ids) GROUP BY parent_id',
            ['ids' => $ids],
            ['ids' => ArrayParameterType::STRING],
        );

        return array_map(intval(...), $rows);
    }

    /**
     * Gives the siblings consecutive positions, the moved entity placed at $position.
     */
    public function reorderSiblings(AttributeEntity $entity, int $position): void
    {
        $qb = $this->createQueryBuilder('e')
            ->andWhere('e.list = :list')
            ->andWhere('e.id != :id')
            ->setParameter('list', $entity->getList()->getId())
            ->setParameter('id', $entity->getId())
            ->addOrderBy('e.position', 'ASC')
            ->addOrderBy('e.value', 'ASC');
        if (null !== $entity->getParent()) {
            $qb->andWhere('e.parent = :parent')->setParameter('parent', $entity->getParent()->getId());
        } else {
            $qb->andWhere('e.parent IS NULL');
        }

        /** @var AttributeEntity[] $siblings */
        $siblings = $qb->getQuery()->getResult();
        $position = max(0, min($position, count($siblings)));
        array_splice($siblings, $position, 0, [$entity]);
        foreach ($siblings as $i => $sibling) {
            if ($sibling->getPosition() !== $i) {
                $sibling->setPosition($i);
            }
        }
    }

    /**
     * @return AttributeEntity[]
     */
    public function findHierarchyEntities(string $listId): array
    {
        return $this->createQueryBuilder('e')
            ->andWhere('e.list = :list')
            ->setParameter('list', $listId)
            ->addOrderBy('e.hierarchyDepth', 'ASC')
            ->addOrderBy('e.position', 'ASC')
            // Siblings of equal position (never moved) as the tree shows them
            ->addOrderBy('e.value', 'ASC')
            ->getQuery()
            ->getResult();
    }
}
