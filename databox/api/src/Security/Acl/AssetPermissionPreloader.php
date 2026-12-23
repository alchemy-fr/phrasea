<?php

declare(strict_types=1);

namespace App\Security\Acl;

use Alchemy\AclBundle\Model\AclUserInterface;
use Alchemy\AclBundle\Repository\UserRepositoryInterface;
use App\Entity\Core\Asset;
use App\Entity\Core\Collection;
use App\Repository\Core\CollectionRepository;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Loads what the voters walk through to grant a list of assets with a handful of
 * queries instead of several per asset: the ancestors of their collections, and the
 * ACEs of the current user on the assets and on those collections.
 */
final readonly class AssetPermissionPreloader
{
    public function __construct(
        private CollectionRepository $collectionRepository,
        private PreloadedPermissionRepository $permissionRepository,
        private UserRepositoryInterface $aclUserRepository,
        private Security $security,
    ) {
    }

    /**
     * @param Asset[] $assets
     */
    public function preload(array $assets): void
    {
        if ([] === $assets) {
            return;
        }

        $collectionIds = [];
        foreach ($assets as $asset) {
            if (null !== $referenceCollection = $asset->getReferenceCollection()) {
                $collectionIds[$referenceCollection->getId()] = true;
            }
            foreach ($asset->getCollections() as $collectionAsset) {
                $collectionIds[$collectionAsset->getCollection()->getId()] = true;
            }
        }

        foreach ($this->collectionRepository->findByIdsWithAncestors(array_keys($collectionIds)) as $collection) {
            while (null !== $collection = $collection->getParent()) {
                $collectionIds[$collection->getId()] = true;
            }
        }

        $user = $this->security->getUser();
        if (!$user instanceof AclUserInterface) {
            return;
        }

        $userId = $user->getId();
        $groupIds = $this->aclUserRepository->getAclGroupsId($user);
        $this->permissionRepository->preload($userId, $groupIds, Asset::OBJECT_TYPE, array_map(
            static fn (Asset $asset): string => $asset->getId(),
            array_values($assets),
        ));
        $this->permissionRepository->preload($userId, $groupIds, Collection::OBJECT_TYPE, array_map(strval(...), array_keys($collectionIds)));
    }
}
