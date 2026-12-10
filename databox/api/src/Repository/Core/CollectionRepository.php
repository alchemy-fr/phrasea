<?php

declare(strict_types=1);

namespace App\Repository\Core;

use App\Entity\Core\Collection;
use App\Entity\Core\CollectionAccess;
use App\Entity\Core\Workspace;
use App\Entity\Core\WorkspaceItemPrivacyInterface;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\Query\Expr;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<Collection>
 */
class CollectionRepository extends ServiceEntityRepository
{
    public function __construct(
        ManagerRegistry $registry,
    ) {
        parent::__construct($registry, Collection::class);
    }

    /**
     * @param string[] $ids
     *
     * @return Collection[]
     */
    public function findByIds(array $ids): array
    {
        return $this->createQueryBuilder('t')
            ->select('t')
            ->andWhere('t.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }

    /**
     * Loads the collections with their ancestors and workspaces, so that walking up their
     * hierarchy (voters, absolute paths) does not lazy-load one parent at a time: one query
     * for the collections, one per level of depth, and one for the workspaces.
     *
     * @param array<mixed> $ids
     *
     * @return array<string, Collection> indexed by ID, the unknown IDs left out
     */
    public function findByIdsWithAncestors(array $ids): array
    {
        // An empty or non-scalar id reaches Postgres as an invalid uuid literal
        // and aborts the whole query, so drop those before querying.
        $ids = array_values(array_unique(array_map(
            static fn ($v): string => (string) $v,
            array_filter($ids, static fn ($v): bool => \is_scalar($v) && '' !== (string) $v),
        )));
        if (empty($ids)) {
            return [];
        }

        $unitOfWork = $this->getEntityManager()->getUnitOfWork();

        $collections = [];
        foreach ($this->findByIds($ids) as $collection) {
            $collections[$collection->getId()] = $collection;
        }

        $all = $collections;
        $level = $collections;
        while (!empty($level)) {
            $next = [];
            $parentIds = [];
            foreach ($level as $collection) {
                $parent = $collection->getParent();
                // Reading the ID of a proxy does not initialize it.
                if (null === $parent || isset($all[$parentId = $parent->getId()])) {
                    continue;
                }
                if ($unitOfWork->isUninitializedObject($parent)) {
                    $parentIds[$parentId] = true;
                } else {
                    $next[$parentId] = $parent;
                }
            }

            if (!empty($parentIds)) {
                // Hydrating them initializes the proxies held by the identity map.
                foreach ($this->findByIds(array_keys($parentIds)) as $parent) {
                    $next[$parent->getId()] = $parent;
                }
            }

            $all += $next;
            $level = $next;
        }

        $workspaceIds = [];
        foreach ($all as $collection) {
            $workspace = $collection->getWorkspace();
            if (null !== $workspace && $unitOfWork->isUninitializedObject($workspace)) {
                $workspaceIds[$workspace->getId()] = true;
            }
        }
        if (!empty($workspaceIds)) {
            $this->getEntityManager()->getRepository(Workspace::class)->findBy(['id' => array_keys($workspaceIds)]);
        }

        return $collections;
    }

    public function findByKey(string $key, string $workspaceId): ?Collection
    {
        return $this->createQueryBuilder('t')
            ->select('t')
            ->andWhere('t.key = :key')
            ->andWhere('t.workspace = :ws')
            ->setParameter('key', $key)
            ->setParameter('ws', $workspaceId)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * Without loading the children (a collection can have thousands of them).
     */
    /**
     * Whether the collection has children outside the trash, whoever may read them: the flag
     * reveals the existence of children the user cannot see.
     */
    public function hasChildren(string $collectionId): bool
    {
        return [] !== $this->createQueryBuilder('t')
            ->select('t.id')
            ->andWhere('t.parent = :id')
            ->andWhere('t.deletedAt IS NULL')
            ->andWhere('t.storyAsset IS NULL')
            ->setParameter('id', $collectionId)
            ->setMaxResults(1)
            ->getQuery()
            ->getScalarResult();
    }

    public function getESQueryBuilder(): QueryBuilder
    {
        return $this
            ->createQueryBuilder('t')
            ->andWhere('t.storyAsset IS NULL')
            ->addOrderBy('t.createdAt', 'DESC')
            ->addOrderBy('t.id', 'ASC')
        ;
    }

    /**
     * Unordered: see CollectionSorter.
     *
     * @param string[] $allowedWorkspaces
     * @param string[] $groups
     *
     * @return list<Collection>
     */
    public function getRootCollections(array $allowedWorkspaces, ?string $userId, array $groups): array
    {
        $supportsLTree = $this->getEntityManager()->getConnection()->getDatabasePlatform() instanceof PostgreSQLPlatform;
        $expr = $this->getEntityManager()->getExpressionBuilder();

        // Same thresholds as the READ of CollectionVoter: an anonymous user only reads the public collections
        $createUserCondition = fn (string $alias) => null !== $userId
            ? $alias.'.userId IN (:users) OR '.$alias.'.privacy > 0'
            : $alias.'.privacy >= '.WorkspaceItemPrivacyInterface::PUBLIC;

        $sub = $this->getEntityManager()->createQueryBuilder()
            ->select('1')
            ->from(CollectionAccess::class, 'a')
            ->andWhere('a.workspace IN (:ws)')
            ->andWhere('IDENTITY(a.collection) <> IDENTITY(ca.collection)')
            ->andWhere($createUserCondition('a'));

        if ($supportsLTree) {
            $sub->andWhere('CONTAINS(a.path, ca.path) = TRUE');
        } else {
            $sub->innerJoin(Collection::class, 'ac', Expr\Join::WITH, 'ac.id = a.collection');
            $sub->andWhere('ac.parent = ca.id');
        }

        $queryBuilder = $this
            ->createQueryBuilder('t')
            ->where($expr->in(
                't.id',
                $this->getEntityManager()->createQueryBuilder()
                    ->select('DISTINCT IDENTITY(ca.collection)')
                    ->from(CollectionAccess::class, 'ca')
                    ->andWhere('ca.workspace IN (:ws)')
                    ->andWhere($createUserCondition('ca'))
                    ->andWhere($expr->not($expr->exists($sub->getDQL())))
                    ->getDQL()
            ))
            ->andWhere('t.deletedAt IS NULL');

        if (null !== $userId) {
            $queryBuilder->setParameter('users', array_merge([$userId], $groups));
        }

        /** @var Collection[] $collections */
        $collections = $queryBuilder
            ->setParameter('ws', $allowedWorkspaces)
            ->getQuery()
            ->getResult();

        // A collection under a trashed parent is in the trash too, which SQL cannot tell without walking the tree
        return array_values(array_filter($collections, fn (Collection $collection): bool => !$collection->isDeleted()));
    }
}
