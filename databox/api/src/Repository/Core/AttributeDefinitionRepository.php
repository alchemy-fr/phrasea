<?php

declare(strict_types=1);

namespace App\Repository\Core;

use Alchemy\AclBundle\Entity\AccessControlEntryRepository;
use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Cache\TemporaryCacheFactory;
use App\Attribute\Type\EntityAttributeType;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributePolicy;
use App\Entity\Core\Workspace;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Symfony\Contracts\Cache\CacheInterface;

/**
 * @extends ServiceEntityRepository<AttributeDefinition>
 */
class AttributeDefinitionRepository extends ServiceEntityRepository
{
    use SecurityAwareTrait;
    public const string OPT_TYPES = 'types';
    public const string OPT_FACET_ENABLED = 'facet_enabled';
    public const string OPT_SUGGEST_ENABLED = 'suggest_enabled';
    public const string OPT_IDS = 'ids';

    private CacheInterface $cache;

    public function __construct(ManagerRegistry $registry, TemporaryCacheFactory $cacheFactory)
    {
        parent::__construct($registry, AttributeDefinition::class);
        $this->cache = $cacheFactory->createCache();
    }

    /**
     * @param string[] $groupIds
     */
    public function addAclConditions(
        QueryBuilder $queryBuilder,
        ?string $userId,
        array $groupIds,
        bool $withConditions = true,
    ): QueryBuilder {
        $rootAlias = $queryBuilder->getRootAliases()[0];
        $queryBuilder
            ->innerJoin($rootAlias.'.policy', 'acl_c')
            ->innerJoin($rootAlias.'.workspace', 'acl_w');

        if (null !== $userId) {
            $queryBuilder
                ->addGroupBy($rootAlias.'.id')
                ->addGroupBy('acl_c.id')
                ->addGroupBy('acl_w.id')
                ->addGroupBy('acl_c.id')
                ->addGroupBy('ap_ace.id')
                ->addGroupBy('w_ace.id');
            AccessControlEntryRepository::joinAcl(
                $queryBuilder,
                $userId,
                $groupIds,
                AttributePolicy::OBJECT_TYPE,
                'acl_c',
                PermissionInterface::VIEW,
                false,
                'ap_ace'
            );
            AccessControlEntryRepository::joinAcl(
                $queryBuilder,
                $userId,
                $groupIds,
                Workspace::OBJECT_TYPE,
                'acl_w',
                PermissionInterface::VIEW,
                false,
                'w_ace',
                paramPrefix: 'w',
            );
            $queryBuilder->setParameter('uid', $userId);
            if ($withConditions) {
                $queryBuilder->andWhere('acl_c.public = true OR ap_ace.id IS NOT NULL');
                $queryBuilder->andWhere('acl_w.public = true OR acl_w.ownerId = :uid OR w_ace.id IS NOT NULL');
            }
        } else {
            if ($withConditions) {
                $queryBuilder->andWhere('acl_c.public = true');
                $queryBuilder->andWhere('acl_w.public = true');
            }
        }

        if ($withConditions) {
            $queryBuilder->andWhere('acl_w.deletedAt IS NULL');
        }

        return $queryBuilder;
    }

    /**
     * @param string[] $groupIds
     */
    public function createQueryBuilderAcl(?string $userId, array $groupIds, bool $withConditions = true): QueryBuilder
    {
        return $this->addAclConditions($this->createQueryBuilder('t'), $userId, $groupIds, $withConditions);
    }

    public function getAttributeDefinitionBySlug(string $workspaceId, string $slug): ?AttributeDefinition
    {
        return $this->findOneBy([
            'slug' => $slug,
            'workspace' => $workspaceId,
        ]);
    }

    /**
     * @return AttributeDefinition[]
     */
    public function getAttributeDefinitions(string $workspaceId): iterable
    {
        return $this->findBy([
            'workspace' => $workspaceId,
        ]);
    }

    /**
     * Every definition, searchable or not, with whether the user may read its values ("allowed").
     *
     * @param string[] $groupIds
     *
     * @return iterable<array<string, mixed>>
     */
    public function getAttributesWithPermission(?string $userId, array $groupIds): iterable
    {
        $queryBuilder = $this
            ->createQueryBuilderAcl(
                $userId,
                $groupIds,
                withConditions: false
            )
            ->select('t.id')
            ->addSelect('t.type')
            ->addSelect('t.slug')
            ->addSelect('t.multiple')
            ->addSelect('t.searchBoost')
            ->addSelect('t.translatable')
            ->addSelect('t.searchable')
            ->addSelect('acl_w.public AS wPublic')
            ->addSelect('acl_c.public AS cPublic')
            ->addSelect('acl_w.id AS workspaceId')
            ->addSelect('acl_w.enabledLocales AS enabledLocales')
        ;

        if (null !== $userId) {
            $queryBuilder->addSelect('acl_w.ownerId AS w_ownerId');
            $queryBuilder->addSelect('w_ace.id AS w_aceId');
            $queryBuilder->addSelect('ap_ace.id AS ap_aceId');
        }

        $isAdmin = $this->isAdmin();

        foreach ($queryBuilder
                     ->getQuery()
                     ->toIterable() as $row) {
            if ($isAdmin) {
                $row['allowed'] = true;
            } else {
                if (null !== $userId) {
                    $row['allowed'] = ($row['wPublic'] || $row['w_ownerId'] === $userId || $row['w_aceId'])
                        && ($row['cPublic'] || $row['ap_aceId']);
                    unset($row['w_ownerId'], $row['w_aceId'], $row['ap_aceId']);
                } else {
                    $row['allowed'] = $row['wPublic'] && $row['cPublic'];
                }
            }

            unset($row['wPublic'], $row['cPublic']);

            yield $row;
        }
    }

    /**
     * Returns every searchable attribute definition, regardless of user permissions.
     * Filter rule conditions are authored by workspace admins and must resolve
     * even when the target user cannot read the referenced attributes.
     *
     * @return iterable<array<string, mixed>>
     */
    public function getAllSearchableAttributes(): iterable
    {
        $queryBuilder = $this
            ->createQueryBuilder('t')
            ->innerJoin('t.workspace', 'w')
            ->select('t.type')
            ->addSelect('t.slug')
            ->addSelect('t.multiple')
            ->addSelect('t.searchBoost')
            ->addSelect('t.translatable')
            ->addSelect('w.id AS workspaceId')
            ->addSelect('w.enabledLocales AS enabledLocales')
            ->andWhere('t.searchable = true')
        ;

        foreach ($queryBuilder
                     ->getQuery()
                     ->toIterable() as $row) {
            $row['allowed'] = true;

            yield $row;
        }
    }

    /**
     * @return iterable<array{slug: string, type: string, multiple: bool, sortable: bool}>
     */
    public function getSortabilityRows(): iterable
    {
        return $this
            ->createQueryBuilder('t')
            ->select('t.slug')
            ->addSelect('t.type')
            ->addSelect('t.multiple')
            ->addSelect('t.sortable')
            ->getQuery()
            ->toIterable();
    }

    /**
     * @param string[]             $groupIds
     * @param array<string, mixed> $options
     *
     * @return AttributeDefinition[]
     */
    public function getSearchableAttributes(?string $userId, array $groupIds, array $options = []): array
    {
        $queryBuilder = $this
            ->createQueryBuilderAcl($userId, $groupIds)
            ->andWhere('t.searchable = true')
        ;

        if ($options[self::OPT_TYPES] ?? null) {
            $queryBuilder
                ->andWhere('t.type IN (:types)')
                ->setParameter('types', $options[self::OPT_TYPES]);
        }

        if ($options[self::OPT_SUGGEST_ENABLED] ?? null) {
            $queryBuilder
                ->andWhere('t.suggest = :suggest')
                ->setParameter('suggest', $options[self::OPT_SUGGEST_ENABLED]);
        }

        if (!empty($options[self::OPT_IDS])) {
            $queryBuilder
                ->andWhere('t.id IN (:ids)')
                ->setParameter('ids', $options[self::OPT_IDS]);
        }

        if ($options[self::OPT_FACET_ENABLED] ?? null) {
            $queryBuilder
                ->andWhere('t.facetEnabled = :fc')
                ->setParameter('fc', $options[self::OPT_FACET_ENABLED]);
        }

        return $queryBuilder
            ->getQuery()
            ->getResult();
    }

    public function findByKey(string $key, string $workspaceId): ?AttributeDefinition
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
     * @return AttributeDefinition[]
     */
    public function getWorkspaceFallbackDefinitions(string $workspaceId): array
    {
        return $this->cache->get('fb,'.$workspaceId, fn (): array => $this
            ->createQueryBuilder('d')
            ->andWhere('d.workspace = :workspace')
            ->andWhere('d.enabled = true')
            ->andWhere('d.fallback IS NOT NULL')
            ->setParameter('workspace', $workspaceId)
            ->addOrderBy('d.position', 'ASC')
            ->addOrderBy('d.name', 'ASC')
            ->getQuery()
            ->getResult());
    }

    /**
     * @return AttributeDefinition[]
     */
    public function getWorkspaceUseAsNameDefinitions(string $workspaceId): array
    {
        return $this->cache->get('uan,'.$workspaceId, fn (): array => $this
            ->createQueryBuilder('d')
            ->andWhere('d.workspace = :workspace')
            ->andWhere('d.enabled = true')
            ->andWhere('d.namePriority IS NOT NULL')
            ->addOrderBy('d.namePriority', 'DESC')
            ->addOrderBy('d.position', 'ASC')
            ->addOrderBy('d.id', 'ASC')
            ->setParameter('workspace', $workspaceId)
            ->getQuery()
            ->getResult());
    }

    /**
     * @return AttributeDefinition[]
     */
    public function getWorkspaceFillFromNameDefinitions(string $workspaceId): array
    {
        return $this->cache->get('ffn,'.$workspaceId, fn (): array => $this
            ->createQueryBuilder('d')
            ->andWhere('d.workspace = :workspace')
            ->andWhere('d.fillFromName = true')
            ->setParameter('workspace', $workspaceId)
            ->getQuery()
            ->getResult());
    }

    /**
     * @return AttributeDefinition[]
     */
    public function getWorkspaceInitializeDefinitions(string $workspaceId): array
    {
        return $this
            ->createQueryBuilder('d')
            ->andWhere('d.workspace = :workspace')
            ->andWhere('d.initialValues IS NOT NULL OR d.readFromMetadata IS NOT NULL')
            ->setParameter('workspace', $workspaceId)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return AttributeDefinition[]
     */
    /**
     * @param string|null $renditionDefinitionId the rendition being written, if any. Definitions
     *                                           scoped to other renditions are left out; a null id
     *                                           (dynamic rendition) only matches unscoped ones.
     *
     * @return AttributeDefinition[]
     */
    public function getWorkspaceWriteMetadataDefinitions(string $workspaceId, ?string $renditionDefinitionId = null): array
    {
        $qb = $this
            ->createQueryBuilder('d')
            ->andWhere('d.workspace = :workspace')
            ->andWhere('d.writeMetadata IS NOT NULL')
            ->setParameter('workspace', $workspaceId);

        if (null === $renditionDefinitionId) {
            $qb->andWhere('SIZE(d.writeMetadataRenditions) = 0');
        } else {
            $qb
                ->andWhere('SIZE(d.writeMetadataRenditions) = 0 OR :renditionDefinition MEMBER OF d.writeMetadataRenditions')
                ->setParameter('renditionDefinition', $renditionDefinitionId);
        }

        return $qb
            ->getQuery()
            ->getResult();
    }

    /**
     * @return AttributeDefinition[]
     */
    public function getWorkspaceDefinitions(string $workspaceId): array
    {
        return $this
            ->createQueryBuilder('d')
            ->andWhere('d.workspace = :workspace')
            ->setParameter('workspace', $workspaceId)
            ->getQuery()
            ->getResult();
    }

    /**
     * The enabled definitions filled by the AI describer integration.
     *
     * @return AttributeDefinition[]
     */
    public function getWorkspaceAiPromptDefinitions(string $workspaceId): array
    {
        return $this
            ->createQueryBuilder('d')
            ->andWhere('d.workspace = :workspace')
            ->andWhere('d.aiPrompt IS NOT NULL')
            ->andWhere('d.enabled = true')
            ->setParameter('workspace', $workspaceId)
            ->addOrderBy('d.position', 'ASC')
            ->addOrderBy('d.name', 'ASC')
            ->getQuery()
            ->getResult();
    }

    public function countWorkspaceDefinitions(string $workspaceId): int
    {
        return (int) $this
            ->createQueryBuilder('d')
            ->select('COUNT(d.id)')
            ->andWhere('d.workspace = :workspace')
            ->setParameter('workspace', $workspaceId)
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return AttributeDefinition[]
     */
    public function getWorkspaceDefinitionOfEntity(string $workspaceId, string $entityListId): array
    {
        return $this
            ->createQueryBuilder('d')
            ->andWhere('d.workspace = :workspace')
            ->andWhere('d.type = :t')
            ->andWhere('d.entityList = :listId')
            ->setParameter('workspace', $workspaceId)
            ->setParameter('t', EntityAttributeType::getName())
            ->setParameter('listId', $entityListId)
            ->getQuery()
            ->getResult();
    }

    /**
     * Entity definitions bound to depths of their list hierarchy.
     *
     * @return AttributeDefinition[]
     */
    public function getHierarchicalDefinitions(string $workspaceId, ?string $entityListId = null): array
    {
        $qb = $this
            ->createQueryBuilder('d')
            ->andWhere('d.workspace = :workspace')
            ->andWhere('d.type = :t')
            ->andWhere('d.entityList IS NOT NULL')
            ->setParameter('workspace', $workspaceId)
            ->setParameter('t', EntityAttributeType::getName());
        if (null !== $entityListId) {
            $qb->andWhere('d.entityList = :listId')->setParameter('listId', $entityListId);
        }

        // The depth bounds are in the JSON options
        return array_values(array_filter(
            $qb->getQuery()->getResult(),
            static fn (AttributeDefinition $d): bool => $d->isHierarchical(),
        ));
    }

    /**
     * @param string[] $ids
     *
     * @return AttributeDefinition[]
     */
    public function findByIds(array $ids): array
    {
        return $this->createQueryBuilder('t')
            ->andWhere('t.id IN (:ids)')
            ->setParameter('ids', $ids)
            ->getQuery()
            ->getResult();
    }
}
