<?php

declare(strict_types=1);

namespace App\Security\Acl;

use Alchemy\AclBundle\Entity\AccessControlEntry;
use Alchemy\AclBundle\Model\AccessControlEntryInterface;
use Alchemy\AclBundle\Repository\DoctrinePermissionRepository;
use Alchemy\AclBundle\Repository\PermissionRepositoryInterface;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\AsDecorator;
use Symfony\Component\DependencyInjection\Attribute\AutowireDecorated;
use Symfony\Contracts\Service\ResetInterface;

/**
 * Answers getAces() from the ACEs loaded beforehand for a list of objects: the voters
 * ask for the ACEs of one object at a time, that is one query per asset and per
 * collection of a page.
 *
 * Any change of an ACE drops what was preloaded.
 */
#[AsDecorator(DoctrinePermissionRepository::class)]
final class PreloadedPermissionRepository implements PermissionRepositoryInterface, ResetInterface
{
    /**
     * @var array<string, AccessControlEntryInterface[]>
     */
    private array $preloaded = [];

    public function __construct(
        #[AutowireDecorated]
        private readonly PermissionRepositoryInterface $decorated,
        private readonly EntityManagerInterface $em,
    ) {
    }

    /**
     * Loads in one query what getAces() returns for each of the objects.
     *
     * @param string[] $groupIds
     * @param string[] $objectIds
     */
    public function preload(string $userId, array $groupIds, string $objectType, array $objectIds): void
    {
        $prefix = self::getKeyPrefix($userId, $groupIds, $objectType);
        $objectIds = array_values(array_unique(array_filter(
            $objectIds,
            fn (string $objectId): bool => !isset($this->preloaded[$prefix.$objectId]),
        )));
        if ([] === $objectIds) {
            return;
        }

        $queryBuilder = $this->em
            ->getRepository(AccessControlEntry::class)
            ->createQueryBuilder('a')
            ->andWhere('a.objectType = :ot')
            ->andWhere('a.objectId IN (:oids) OR a.objectId IS NULL')
            ->setParameter('ot', $objectType)
            ->setParameter('oids', $objectIds)
            ->setParameter('ut', AccessControlEntryInterface::TYPE_USER_VALUE)
            ->setParameter('uid', $userId)
            ->addOrderBy('a.createdAt', 'ASC');

        $userWhere = ['a.userType = :ut AND a.userId = :uid OR a.userId IS NULL'];
        if ([] !== $groupIds) {
            $userWhere[] = 'a.userType = :gt AND a.userId IN (:gids)';
            $queryBuilder
                ->setParameter('gt', AccessControlEntryInterface::TYPE_GROUP_VALUE)
                ->setParameter('gids', $groupIds);
        }
        $queryBuilder->andWhere($queryBuilder->expr()->orX(...$userWhere));

        $acesByObject = array_fill_keys($objectIds, []);
        /** @var AccessControlEntryInterface $ace */
        foreach ($queryBuilder->getQuery()->getResult() as $ace) {
            $objectId = $ace->getObjectId();
            if (null === $objectId) {
                // An ACE of the whole type applies to every object, at its place in the creation order
                foreach ($objectIds as $id) {
                    $acesByObject[$id][] = $ace;
                }
            } elseif (isset($acesByObject[$objectId])) {
                $acesByObject[$objectId][] = $ace;
            }
        }

        foreach ($acesByObject as $objectId => $aces) {
            $this->preloaded[$prefix.$objectId] = $aces;
        }
    }

    /**
     * @param string[] $groupIds
     *
     * @return AccessControlEntryInterface[]
     */
    public function getAces(string $userId, array $groupIds, string $objectType, ?string $objectId): array
    {
        if (null !== $objectId && [] !== $this->preloaded) {
            $key = self::getKeyPrefix($userId, $groupIds, $objectType).$objectId;
            if (isset($this->preloaded[$key])) {
                return $this->preloaded[$key];
            }
        }

        return $this->decorated->getAces($userId, $groupIds, $objectType, $objectId);
    }

    public function reset(): void
    {
        $this->preloaded = [];
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return AccessControlEntryInterface[]
     */
    public function findAcesByParams(array $params = []): array
    {
        return $this->decorated->findAcesByParams($params);
    }

    /**
     * @param array<string, mixed> $params
     */
    public function deleteAcesByParams(array $params = []): void
    {
        $this->preloaded = [];
        $this->decorated->deleteAcesByParams($params);
    }

    /**
     * @return string[]
     */
    public function getAllowedUserIds(string $objectType, string $objectId, int $permission): array
    {
        return $this->decorated->getAllowedUserIds($objectType, $objectId, $permission);
    }

    /**
     * @return string[]
     */
    public function getAllowedGroupIds(string $objectType, string $objectId, int $permission): array
    {
        return $this->decorated->getAllowedGroupIds($objectType, $objectId, $permission);
    }

    /**
     * @return AccessControlEntryInterface[]
     */
    public function getObjectAces(string $objectType, ?string $objectId): array
    {
        return $this->decorated->getObjectAces($objectType, $objectId);
    }

    public function findAce(int $userType, ?string $userId, string $objectType, string $objectId, ?string $parentId = null): ?AccessControlEntryInterface
    {
        return $this->decorated->findAce($userType, $userId, $objectType, $objectId, $parentId);
    }

    /**
     * @return AccessControlEntryInterface[]
     */
    public function findAces(int $userType, ?string $userId, string $objectType, string $objectId): array
    {
        return $this->decorated->findAces($userType, $userId, $objectType, $objectId);
    }

    /**
     * @param array<string, mixed>|null $metadata
     */
    public function updateOrCreateAce(
        int $userType,
        string $userId,
        string $objectType,
        ?string $objectId,
        int $mask,
        ?array $metadata = [],
        ?string $parentId = null,
        bool $append = false,
        ?AccessControlEntryInterface &$previousAce = null,
    ): AccessControlEntryInterface {
        $this->preloaded = [];

        return $this->decorated->updateOrCreateAce($userType, $userId, $objectType, $objectId, $mask, $metadata, $parentId, $append, $previousAce);
    }

    public function deleteAce(
        int $userType,
        string $userId,
        string $objectType,
        ?string $objectId,
        ?string $parentId = null,
        ?AccessControlEntryInterface &$previousAce = null,
    ): bool {
        $this->preloaded = [];

        return $this->decorated->deleteAce($userType, $userId, $objectType, $objectId, $parentId, $previousAce);
    }

    /**
     * @param string[] $groupIds
     */
    private static function getKeyPrefix(string $userId, array $groupIds, string $objectType): string
    {
        sort($groupIds);

        return $userId.'|'.implode(',', $groupIds).'|'.$objectType.'|';
    }
}
