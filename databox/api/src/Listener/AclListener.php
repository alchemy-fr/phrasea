<?php

declare(strict_types=1);

namespace App\Listener;

use Alchemy\AclBundle\Event\AclDeleteEvent;
use Alchemy\AclBundle\Event\AclEvent;
use Alchemy\AclBundle\Event\AclUpsertEvent;
use Alchemy\AclBundle\Mapping\ObjectMapping;
use Alchemy\AclBundle\Model\AccessControlEntryInterface;
use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\ESBundle\Indexer\Operation;
use Alchemy\ESBundle\Indexer\SearchIndexer;
use App\Api\Mapper\Output\CollectionOutputMapper;
use App\Consumer\Handler\Search\AclAddUserToCollection;
use App\Consumer\Handler\Search\AclAddUserToCollectionAssets;
use App\Consumer\Handler\Search\AclAddUserToWorkspaceAssets;
use App\Consumer\Handler\Search\AclAddUserToWorkspaceCollections;
use App\Consumer\Handler\Search\ComputeCollectionBranch;
use App\Consumer\Handler\Search\ComputeWorkspaceCollections;
use App\Consumer\Handler\Search\IndexAllAssets;
use App\Consumer\Handler\Search\IndexAllCollections;
use App\Consumer\Handler\Search\IndexCollectionBranch;
use App\Consumer\MessageDeduplication;
use App\Entity\Basket\Basket;
use App\Entity\Core\Asset;
use App\Entity\Core\Collection;
use App\Entity\Core\Workspace;
use App\Entity\Template\AssetDataTemplate;
use App\Model\AuditLogActionEnum;
use App\Security\Voter\DataboxExtraPermissionInterface;
use App\Service\Log\AuditLogManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Contracts\Cache\TagAwareCacheInterface;

#[AsEventListener(event: AclUpsertEvent::NAME, method: 'onAclUpsert')]
#[AsEventListener(event: AclDeleteEvent::NAME, method: 'onAclDelete')]
readonly class AclListener
{
    public function __construct(
        private SearchIndexer $searchIndexer,
        private ObjectMapping $objectMapping,
        private MessageBusInterface $bus,
        private TagAwareCacheInterface $collectionCache,
        private AuditLogManager $auditLogManager,
        private EntityManagerInterface $em,
    ) {
    }

    public function onAclUpsert(AclUpsertEvent $event): void
    {
        $this->logChange($event, $event->getPermissions(), $event->getMetadata());

        $this->handleChange(
            $event,
            $event->getPermissions(),
            $event->getMetadata(),
        );
    }

    public function onAclDelete(AclDeleteEvent $event): void
    {
        if (null === $event->getPreviousPermissions()) {
            throw new \LogicException('Previous permissions must be set for ACL delete events');
        }

        $this->logChange($event, null, null);

        $this->handleChange(
            $event,
            0,
            [],
        );
    }

    /**
     * An ACE given on a type (without object ID) is logged without object ID.
     *
     * @param array<string, mixed>|null $newMetadata
     */
    private function logChange(AclEvent $event, ?int $newPermissions, ?array $newMetadata): void
    {
        $previousPermissions = $event->getPreviousPermissions();
        if (null === $newPermissions) {
            $action = AuditLogActionEnum::PermissionRevoked;
        } elseif (null === $previousPermissions) {
            $action = AuditLogActionEnum::PermissionGranted;
        } elseif ($previousPermissions === $newPermissions && ($event->getPreviousMetadata() ?? []) === $newMetadata) {
            return;
        } else {
            $action = AuditLogActionEnum::PermissionChanged;
        }

        /** @var class-string<object> $objectClass */
        $objectClass = $this->objectMapping->getClassName($event->getObjectType());
        $objectId = $event->getObjectId();
        $object = null !== $objectId ? $this->em->find($objectClass, $objectId) : null;

        $data = [
            'userType' => array_search($event->getUserType(), AccessControlEntryInterface::USER_TYPES, true) ?: $event->getUserType(),
            'userId' => $event->getUserId(),
            'aclObjectType' => $event->getObjectType(),
            'previousMask' => $previousPermissions,
            'mask' => $newPermissions,
            'previousPermissions' => self::getPermissionNames($previousPermissions ?? 0),
            'permissions' => self::getPermissionNames($newPermissions ?? 0),
            'previousMetadata' => $event->getPreviousMetadata(),
            'metadata' => $newMetadata,
        ];

        if (null !== $object) {
            $this->auditLogManager->log($action, $object, $data);
        } else {
            $this->auditLogManager->logRaw($action, $objectClass, $objectId, null, null, $data);
        }
        $this->em->flush();
    }

    /**
     * @return string[]
     */
    private static function getPermissionNames(int $mask): array
    {
        return array_keys(array_filter(
            PermissionInterface::PERMISSIONS,
            static fn (int $permission): bool => ($mask & $permission) === $permission,
        ));
    }

    private function hasPermission(int $permissions, int $permissionToCheck): bool
    {
        return ($permissions & $permissionToCheck) === $permissionToCheck;
    }

    /**
     * @param int[] $permissionsToCheck
     */
    private function hasOneOfPermissions(int $permissions, array $permissionsToCheck): bool
    {
        return array_any($permissionsToCheck, fn ($permission) => $this->hasPermission($permissions, $permission));
    }

    /**
     * @param array<string, mixed> $newMetadata
     */
    private function handleChange(AclEvent $event, int $newPermissions, array $newMetadata): void
    {
        $previousPermissions = $event->getPreviousPermissions() ?? 0;

        $objectClass = $this->objectMapping->getClassName($event->getObjectType());
        $assetsHandled = false;
        $collectionsHandled = false;
        $computeCollectionBranch = true;

        switch ($objectClass) {
            case Workspace::class:
                $assetDiscriminantPerms = [
                    PermissionInterface::CHILD_VIEW,
                    PermissionInterface::CHILD_OWNER,
                    PermissionInterface::OWNER,
                ];

                if (!$this->hasOneOfPermissions($previousPermissions, $assetDiscriminantPerms)) {
                    if ($this->hasOneOfPermissions($newPermissions, $assetDiscriminantPerms)) {
                        $this->bus->dispatch(new AclAddUserToWorkspaceAssets($event->getObjectId(), $event->getUserType(), $event->getUserId()));
                    }

                    $assetsHandled = true;
                } elseif ($this->hasOneOfPermissions($newPermissions, $assetDiscriminantPerms)) {
                    $assetsHandled = true;
                }

                if ($this->shouldStillReindexAssets($assetsHandled, $event, $newPermissions, $newMetadata, [
                    PermissionInterface::CHILD_DELETE,
                    PermissionInterface::CHILD_OWNER,
                    PermissionInterface::OWNER,
                ])) {
                    $assetsHandled = false;
                }

                $collectionDiscriminantPerms = [
                    PermissionInterface::OWNER,
                ];

                if (!$this->hasOneOfPermissions($previousPermissions, $collectionDiscriminantPerms)) {
                    if ($this->hasOneOfPermissions($newPermissions, $collectionDiscriminantPerms)) {
                        $this->bus->dispatch(new AclAddUserToWorkspaceCollections($event->getObjectId(), $event->getUserType(), $event->getUserId()));
                    }

                    $collectionsHandled = true;
                } elseif ($this->hasOneOfPermissions($newPermissions, $collectionDiscriminantPerms)) {
                    $collectionsHandled = true;
                    $computeCollectionBranch = false;
                }
                break;
            case Collection::class:
                $assetDiscriminantPerms = [
                    PermissionInterface::VIEW,
                    PermissionInterface::CHILD_VIEW,
                    PermissionInterface::CHILD_OWNER,
                    PermissionInterface::OWNER,
                ];

                if (!$this->hasOneOfPermissions($previousPermissions, $assetDiscriminantPerms)) {
                    $assetsHandled = true;
                    if ($this->hasOneOfPermissions($newPermissions, $assetDiscriminantPerms)) {
                        $collectionId = $event->getObjectId();
                        if (null === $collectionId) {
                            // An ACE on every collection only reaches the assets linked to one of them, and
                            // not those in the trash: they are reindexed (see AssetPermissionComputer)
                            $assetsHandled = false;
                        } else {
                            $this->bus->dispatch(new AclAddUserToCollectionAssets($collectionId, $event->getUserType(), $event->getUserId()));
                        }
                    }
                } elseif ($this->hasOneOfPermissions($newPermissions, $assetDiscriminantPerms)) {
                    $assetsHandled = true;
                }

                if ($this->shouldStillReindexAssets($assetsHandled, $event, $newPermissions, $newMetadata, [
                    PermissionInterface::DELETE,
                    PermissionInterface::CHILD_DELETE,
                    PermissionInterface::CHILD_OWNER,
                    PermissionInterface::OWNER,
                ])) {
                    $assetsHandled = false;
                }

                $collectionDiscriminantPerms = [
                    PermissionInterface::VIEW,
                    PermissionInterface::OWNER,
                ];

                if (!$this->hasOneOfPermissions($previousPermissions, $collectionDiscriminantPerms)) {
                    if ($this->hasOneOfPermissions($newPermissions, $collectionDiscriminantPerms)) {
                        $collectionId = $event->getObjectId();
                        if (null === $collectionId) {
                            $this->bus->dispatch(new AclAddUserToWorkspaceCollections(null, $event->getUserType(), $event->getUserId()));
                        } else {
                            $this->bus->dispatch(new AclAddUserToCollection($collectionId, $event->getUserType(), $event->getUserId()));
                        }
                    }

                    $collectionsHandled = true;
                } elseif ($this->hasOneOfPermissions($newPermissions, $collectionDiscriminantPerms)) {
                    $collectionsHandled = true;
                    $computeCollectionBranch = false;
                }
                break;
        }

        $this->indexObject($event->getObjectType(), $event->getObjectId(), $assetsHandled, $collectionsHandled, $computeCollectionBranch);
    }

    /**
     * Whether the deletion or quarantine rights indexed on the assets change: the incremental update
     * of the assets only adds readers.
     *
     * @param int[]                $deletePerms the permissions granting the deletion of the assets of the object
     * @param array<string, mixed> $newMetadata
     */
    private function shouldStillReindexAssets(bool $assetHandled, AclEvent $event, int $newPermissions, array $newMetadata, array $deletePerms): bool
    {
        if (!$assetHandled) {
            return false;
        }

        $previousPermissions = $event->getPreviousPermissions() ?? 0;
        foreach ($deletePerms as $perm) {
            if (!$this->hasPermission($previousPermissions, $perm)) {
                if ($this->hasPermission($newPermissions, $perm)) {
                    return true;
                }
            } elseif (!$this->hasPermission($newPermissions, $perm)) {
                return true;
            }
        }

        $assetDiscriminantMetadata = [DataboxExtraPermissionInterface::PERM_QUARANTINE];
        $previousMetadata = $event->getPreviousMetadata() ?? [];

        foreach ($assetDiscriminantMetadata as $metadata) {
            if (!in_array($metadata, $previousMetadata, true)) {
                if (in_array($metadata, $newMetadata, true)) {
                    return true;
                }
            } elseif (!in_array($metadata, $newMetadata, true)) {
                return true;
            }
        }

        return false;
    }

    private function indexObject(string $objectType, ?string $objectId, bool $assetsHandled, bool $collectionsHandled, bool $computeCollectionBranch): void
    {
        $this->collectionCache->invalidateTags([CollectionOutputMapper::COLLECTION_CACHE_NS]);

        $objectClass = $this->objectMapping->getClassName($objectType);

        if (null === $objectId) {
            switch ($objectClass) {
                case Workspace::class:
                case Asset::class:
                    if (!$assetsHandled) {
                        $this->bus->dispatch(IndexAllAssets::dispatchable());
                    }
                    break;
                case Collection::class:
                    if (!$collectionsHandled) {
                        $this->bus->dispatch(MessageDeduplication::coalesce(new ComputeCollectionBranch(null)));
                        $this->bus->dispatch(IndexAllCollections::dispatchable());
                    }
                    if (!$assetsHandled) {
                        $this->bus->dispatch(IndexAllAssets::dispatchable());
                    }
                    break;
            }

            return;
        }

        switch ($objectClass) {
            case Workspace::class:
                if (!$assetsHandled) {
                    $this->bus->dispatch(IndexAllAssets::dispatchable($objectId));
                }
                if (!$collectionsHandled) {
                    $this->bus->dispatch(IndexAllCollections::dispatchable($objectId));
                }
                if ($computeCollectionBranch) {
                    $this->bus->dispatch(MessageDeduplication::coalesce(new ComputeWorkspaceCollections($objectId)));
                }
                break;
            case Asset::class:
            case Basket::class:
            case AssetDataTemplate::class:
                $this->searchIndexer->scheduleObjectsIndex($objectClass, [$objectId], Operation::Upsert);
                break;
            case Collection::class:
                if (!$collectionsHandled || !$assetsHandled) {
                    $this->bus->dispatch(MessageDeduplication::coalesce(new IndexCollectionBranch($objectId, !$assetsHandled)));
                }
                if ($computeCollectionBranch) {
                    $this->bus->dispatch(MessageDeduplication::coalesce(new ComputeCollectionBranch($objectId)));
                }
                break;
        }
    }
}
