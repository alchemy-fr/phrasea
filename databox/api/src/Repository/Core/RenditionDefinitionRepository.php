<?php

declare(strict_types=1);

namespace App\Repository\Core;

use Alchemy\AclBundle\Entity\AccessControlEntryRepository;
use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\RenditionPolicy;
use App\Entity\Core\Workspace;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<RenditionDefinition>
 */
class RenditionDefinitionRepository extends ServiceEntityRepository
{
    use SecurityAwareTrait;

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RenditionDefinition::class);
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
                ->addGroupBy('rp_ace.id')
                ->addGroupBy('rp_child_ace.id')
                ->addGroupBy('w_ace.id');
            AccessControlEntryRepository::joinAcl(
                $queryBuilder,
                $userId,
                $groupIds,
                RenditionPolicy::OBJECT_TYPE,
                'acl_c',
                PermissionInterface::VIEW,
                false,
                'rp_ace'
            );
            AccessControlEntryRepository::joinAcl(
                $queryBuilder,
                $userId,
                $groupIds,
                RenditionPolicy::OBJECT_TYPE,
                'acl_c',
                PermissionInterface::CHILD_VIEW,
                false,
                'rp_child_ace',
                paramPrefix: 'rpc',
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
                $queryBuilder->andWhere('acl_c.public = true OR rp_ace.id IS NOT NULL OR rp_child_ace.id IS NOT NULL');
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
}
