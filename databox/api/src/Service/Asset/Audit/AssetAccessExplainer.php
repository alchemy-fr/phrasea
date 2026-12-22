<?php

declare(strict_types=1);

namespace App\Service\Asset\Audit;

use Alchemy\AclBundle\Model\AccessControlEntryInterface;
use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AclBundle\Security\PermissionManager;
use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use App\Api\Mapper\Output\GroupOutputTrait;
use App\Api\Mapper\Output\UserOutputTrait;
use App\Api\Model\Output\Audit\AssetAccessConditionsOutput;
use App\Api\Model\Output\Audit\AssetAccessGrantOutput;
use App\Api\Model\Output\Audit\AssetAccessOutput;
use App\Api\Model\Output\Audit\AssetAccessSourceOutput;
use App\Elasticsearch\AssetPermissionComputer;
use App\Entity\Core\Asset;
use App\Entity\Core\Collection;
use App\Entity\Core\Workspace;
use App\Security\AttributeFilterManager;
use App\Security\Voter\AbstractVoter;
use App\Security\Voter\DataboxExtraPermissionInterface;
use App\Service\Asset\Attribute\AssetNameResolver;
use App\Service\User\UserPreloader;
use App\Service\Workspace\TermsManager;

/**
 * Who may access an asset, with the origin of each access.
 *
 * The rules are those of AssetVoter, CollectionVoter and WorkspaceVoter. AssetPermissionComputer applies
 * them too for the index, where the origins are lost: whoever it lets view an asset has a "view" grant here.
 *
 * A grant only counts for the users who may read the workspace. The admins, whom no rule restricts, are
 * not listed.
 */
final class AssetAccessExplainer
{
    use GroupOutputTrait;
    use SecurityAwareTrait;
    use UserOutputTrait;

    final public const string VIEW = 'view';
    final public const string EDIT_ATTRIBUTES = 'edit_attributes';
    final public const string EDIT = 'edit';
    final public const string SHARE = 'share';
    final public const string DELETE = 'delete';
    final public const string OWNER = 'owner';
    final public const string EDIT_PERMISSIONS = 'edit_permissions';

    /**
     * What the owner of the asset, or of its reference collection, may do.
     */
    private const array OWNER_PERMISSIONS = [
        self::VIEW,
        self::EDIT_ATTRIBUTES,
        self::EDIT,
        self::SHARE,
        self::DELETE,
        self::OWNER,
    ];

    /**
     * For each permission on the asset, the ACE permissions giving it: any of them does.
     */
    private const array ASSET_ACE_PERMISSIONS = [
        self::VIEW => [PermissionInterface::VIEW, PermissionInterface::OWNER],
        self::EDIT_ATTRIBUTES => [PermissionInterface::EDIT, PermissionInterface::OWNER],
        self::EDIT => [PermissionInterface::OPERATOR, PermissionInterface::OWNER],
        self::SHARE => [PermissionInterface::SHARE],
        self::DELETE => [PermissionInterface::DELETE, PermissionInterface::OWNER],
        self::OWNER => [PermissionInterface::OWNER],
    ];

    private const array COLLECTION_ACE_PERMISSIONS = [
        self::VIEW => [PermissionInterface::VIEW, PermissionInterface::CHILD_VIEW, PermissionInterface::CHILD_OWNER, PermissionInterface::OWNER],
        self::EDIT_ATTRIBUTES => [PermissionInterface::CHILD_EDIT, PermissionInterface::CHILD_OWNER, PermissionInterface::OWNER],
        self::EDIT => [PermissionInterface::CHILD_OPERATOR, PermissionInterface::CHILD_OWNER, PermissionInterface::OWNER],
        self::SHARE => [PermissionInterface::CHILD_SHARE],
        self::DELETE => [PermissionInterface::DELETE, PermissionInterface::CHILD_DELETE, PermissionInterface::CHILD_OWNER, PermissionInterface::OWNER],
        self::OWNER => [PermissionInterface::CHILD_OWNER, PermissionInterface::OWNER],
    ];

    private const array WORKSPACE_ACE_PERMISSIONS = [
        self::VIEW => [PermissionInterface::CHILD_VIEW, PermissionInterface::CHILD_OWNER, PermissionInterface::OWNER],
        self::EDIT_ATTRIBUTES => [PermissionInterface::CHILD_EDIT, PermissionInterface::CHILD_OWNER, PermissionInterface::OWNER],
        self::EDIT => [PermissionInterface::CHILD_OPERATOR, PermissionInterface::CHILD_OWNER, PermissionInterface::OWNER],
        self::SHARE => [PermissionInterface::CHILD_SHARE, PermissionInterface::OWNER],
        self::DELETE => [PermissionInterface::CHILD_DELETE, PermissionInterface::CHILD_OWNER, PermissionInterface::OWNER],
        self::OWNER => [PermissionInterface::CHILD_OWNER, PermissionInterface::OWNER],
        self::EDIT_PERMISSIONS => [PermissionInterface::OWNER],
    ];

    private const array PERMISSION_ORDER = [
        self::VIEW,
        self::EDIT_ATTRIBUTES,
        self::EDIT,
        self::SHARE,
        self::DELETE,
        self::OWNER,
        self::EDIT_PERMISSIONS,
    ];

    public function __construct(
        private readonly PermissionManager $permissionManager,
        private readonly AssetNameResolver $assetNameResolver,
        private readonly TermsManager $termsManager,
        private readonly AttributeFilterManager $attributeFilterManager,
        private readonly UserPreloader $userPreloader,
    ) {
    }

    public function explain(Asset $asset): AssetAccessOutput
    {
        [$privacy, $privacySource, $grants] = $this->resolve($asset);
        $grants = self::withEditPermissions($grants);

        $this->userPreloader->preload(array_map(
            static fn (AssetAccessGrant $grant): ?string => AccessControlEntryInterface::TYPE_USER_VALUE === $grant->userType ? $grant->userId : null,
            $grants,
        ));

        /** @var array<string, AssetAccessSourceOutput> $sources */
        $sources = [];
        $getSource = function (Asset|Collection|Workspace $source) use (&$sources, $asset): AssetAccessSourceOutput {
            return $sources[$source->getId()] ??= $this->createSource($source, $asset);
        };

        $output = new AssetAccessOutput();
        $output->privacy = $privacy;
        $output->privacySource = $getSource($privacySource);
        $output->conditions = $this->createConditions($asset);
        $output->grants = array_map(fn (AssetAccessGrant $grant): AssetAccessGrantOutput => $this->createGrant($grant, $getSource($grant->source)), $grants);

        return $output;
    }

    /**
     * @return array{0: int, 1: Asset|Collection, 2: array<string, AssetAccessGrant>} the privacy, what gives it, and the grants
     */
    private function resolve(Asset $asset): array
    {
        $privacy = $asset->getPrivacy();
        $privacySource = $asset;
        $openTo = static function (int $sourcePrivacy, Asset|Collection $source) use (&$privacy, &$privacySource): void {
            if ($sourcePrivacy > $privacy) {
                $privacy = $sourcePrivacy;
                $privacySource = $source;
            }
        };

        $grants = [];
        $this->addOwner($grants, $asset->getOwnerId(), $asset, self::OWNER_PERMISSIONS);
        $this->addAces($grants, $asset, self::ASSET_ACE_PERMISSIONS);

        $workspaceGrants = [];
        $workspace = $asset->getWorkspace();
        $this->addOwner($workspaceGrants, $workspace->getOwnerId(), $workspace, self::PERMISSION_ORDER);
        $this->addAces($workspaceGrants, $workspace, self::WORKSPACE_ACE_PERMISSIONS);

        foreach ($asset->getCollections() as $collectionAsset) {
            $collection = $collectionAsset->getCollection();
            $isReferenceCollection = $collection->getId() === $asset->getReferenceCollectionId();
            // A trashed collection opens nothing, except the reference one: its assets are trashed with it
            if (!$isReferenceCollection && $collection->isDeleted()) {
                continue;
            }

            $storyAsset = $collection->getStoryAsset();
            if (null !== $storyAsset) {
                [$storyPrivacy, , $storyGrants] = $this->resolve($storyAsset);
                $openTo($storyPrivacy, $storyAsset);
                foreach ($storyGrants as $grant) {
                    $permissions = $grant->has(self::VIEW) ? [self::VIEW] : [];
                    // Whoever edits a story deletes the assets created in it
                    if ($isReferenceCollection && $grant->has(self::EDIT)) {
                        $permissions[] = self::DELETE;
                    }
                    if ($grant->source instanceof Workspace) {
                        $permissions = array_values(array_diff($permissions, $workspaceGrants[$grant->getKey()]->permissions ?? []));
                    }
                    self::add($grants, new AssetAccessGrant($grant->userType, $grant->userId, $grant->reason, $storyAsset, $permissions));
                }
            }

            for ($container = $collection; null !== $container; $container = $container->getParent()) {
                $openTo(AssetPermissionComputer::getAssetPrivacyOpenedByCollection($container->getPrivacy()), $storyAsset ?? $container);
                $this->addCollection($grants, $container, $storyAsset, $isReferenceCollection);
            }
        }

        foreach ($workspaceGrants as $grant) {
            self::add($grants, $grant);
        }

        return [$privacy, $privacySource, $grants];
    }

    /**
     * @param array<string, AssetAccessGrant> $grants
     * @param Asset|null                      $storyAsset the story the collection holds the assets of
     */
    private function addCollection(array &$grants, Collection $collection, ?Asset $storyAsset, bool $isReferenceCollection): void
    {
        $limit = $isReferenceCollection ? self::OWNER_PERMISSIONS : [self::VIEW];
        $ownerPermissions = $limit;
        if (null !== $storyAsset) {
            // The story decides who reads and deletes its assets, whoever owns its collection
            $limit = array_diff($limit, [self::DELETE]);
            $ownerPermissions = array_diff($limit, [self::VIEW]);
        }

        $source = $storyAsset ?? $collection;
        $this->addOwner($grants, $collection->getOwnerId(), $source, array_values($ownerPermissions));
        $this->addAces(
            $grants,
            $collection,
            array_intersect_key(self::COLLECTION_ACE_PERMISSIONS, array_flip($limit)),
            $source,
            $isReferenceCollection,
        );
    }

    /**
     * @param array<string, AssetAccessGrant> $grants
     * @param string[]                        $permissions
     */
    private function addOwner(array &$grants, ?string $ownerId, Asset|Collection|Workspace $source, array $permissions): void
    {
        if (null !== $ownerId) {
            self::add($grants, new AssetAccessGrant(
                AccessControlEntryInterface::TYPE_USER_VALUE,
                $ownerId,
                AssetAccessGrantOutput::REASON_OWNER,
                $source,
                $permissions,
            ));
        }
    }

    /**
     * @param array<string, AssetAccessGrant> $grants
     * @param array<string, int[]>            $acePermissions the ACE permissions giving each permission
     * @param Asset|Collection|Workspace|null $source         the object to name instead of the one holding the ACEs
     */
    private function addAces(
        array &$grants,
        Asset|Collection|Workspace $object,
        array $acePermissions,
        Asset|Collection|Workspace|null $source = null,
        bool $withDelegation = true,
    ): void {
        foreach ($this->permissionManager->getObjectAces($object) as $ace) {
            $permissions = array_keys(array_filter(
                $acePermissions,
                static fn (array $any): bool => array_any($any, static fn (int $permission): bool => $ace->hasPermission($permission)),
            ));

            self::add($grants, new AssetAccessGrant(
                $ace->getUserType(),
                $ace->getUserId(),
                AssetAccessGrantOutput::REASON_ACE,
                $source ?? $object,
                $permissions,
                $withDelegation && in_array(DataboxExtraPermissionInterface::PERM_EDIT_PERMISSIONS, $ace->getMetadata(), true),
            ));
        }
    }

    /**
     * @param array<string, AssetAccessGrant> $grants
     */
    private static function add(array &$grants, AssetAccessGrant $grant): void
    {
        if ([] === $grant->permissions && !$grant->canDelegate) {
            return;
        }

        $key = $grant->getKey();
        if (!isset($grants[$key])) {
            $grants[$key] = $grant;

            return;
        }

        $grants[$key]->permissions = array_values(array_unique([...$grants[$key]->permissions, ...$grant->permissions]));
        $grants[$key]->canDelegate = $grants[$key]->canDelegate || $grant->canDelegate;
    }

    /**
     * Editing the permissions of the asset takes both its ownership and the extra permission, which may come
     * from two sources. Both held through different groups, or one by a group and the other by one of its
     * members, are not matched: the members of the groups are unknown here.
     *
     * @param array<string, AssetAccessGrant> $grants
     *
     * @return list<AssetAccessGrant>
     */
    private static function withEditPermissions(array $grants): array
    {
        $owners = [];
        $everybodyOwns = false;
        $everybodyDelegates = false;
        foreach ($grants as $grant) {
            if ($grant->has(self::OWNER)) {
                $owners[$grant->getPrincipalKey()] = true;
                $everybodyOwns = $everybodyOwns || null === $grant->userId;
            }
            $everybodyDelegates = $everybodyDelegates || ($grant->canDelegate && null === $grant->userId);
        }

        foreach ($grants as $grant) {
            $isDelegatingOwner = $grant->canDelegate && ($everybodyOwns || isset($owners[$grant->getPrincipalKey()]));
            if (($isDelegatingOwner || ($everybodyDelegates && $grant->has(self::OWNER))) && !$grant->has(self::EDIT_PERMISSIONS)) {
                $grant->permissions[] = self::EDIT_PERMISSIONS;
            }
        }

        return array_values(array_filter($grants, static fn (AssetAccessGrant $grant): bool => [] !== $grant->permissions));
    }

    private function createGrant(AssetAccessGrant $grant, AssetAccessSourceOutput $source): AssetAccessGrantOutput
    {
        $isUser = AccessControlEntryInterface::TYPE_USER_VALUE === $grant->userType;

        $output = new AssetAccessGrantOutput();
        if (null === $grant->userId) {
            $output->principal = $isUser ? AssetAccessGrantOutput::PRINCIPAL_ALL_USERS : AssetAccessGrantOutput::PRINCIPAL_ALL_GROUPS;
        } elseif ($isUser) {
            $output->principal = AssetAccessGrantOutput::PRINCIPAL_USER;
            $output->user = $this->transformUser($grant->userId);
        } else {
            $output->principal = AssetAccessGrantOutput::PRINCIPAL_GROUP;
            $output->group = $this->transformGroup($grant->userId);
        }
        $output->reason = $grant->reason;
        $output->source = $source;
        $output->permissions = array_values(array_intersect(self::PERMISSION_ORDER, $grant->permissions));

        return $output;
    }

    private function createSource(Asset|Collection|Workspace $source, Asset $asset): AssetAccessSourceOutput
    {
        $output = new AssetAccessSourceOutput();
        $output->type = match (true) {
            $source === $asset => AssetAccessSourceOutput::TYPE_ASSET,
            $source instanceof Asset => AssetAccessSourceOutput::TYPE_STORY,
            $source instanceof Collection => AssetAccessSourceOutput::TYPE_COLLECTION,
            $source instanceof Workspace => AssetAccessSourceOutput::TYPE_WORKSPACE,
        };

        if ($source !== $asset && !$this->isGranted(AbstractVoter::READ, $source)) {
            $output->hidden = true;

            return $output;
        }

        $output->id = $source->getId();
        $output->name = $source instanceof Asset ? $this->assetNameResolver->resolveNameAsString($source) : $source->getName();

        return $output;
    }

    private function createConditions(Asset $asset): AssetAccessConditionsOutput
    {
        $workspace = $asset->getWorkspace();

        $output = new AssetAccessConditionsOutput();
        $output->workspacePublic = $workspace->isPublic();
        $output->termsRequired = null !== $this->termsManager->getCurrentTerms($workspace);
        $output->attributeFilterRules = [] !== $this->attributeFilterManager->getWorkspaceConditions($workspace->getId());
        $output->deleted = $asset->isDeleted();
        $output->status = $asset->getStatus();

        return $output;
    }
}
