<?php

declare(strict_types=1);

namespace App\Security\Voter;

use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\CoreBundle\Cache\TemporaryCacheFactory;
use App\Entity\Core\Collection;
use App\Entity\Core\WorkspaceItemPrivacyInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Contracts\Cache\CacheInterface;

class CollectionVoter extends AbstractVoter implements AssetContainerVoterInterface
{
    final public const string SCOPE_PREFIX = 'collection:';

    private readonly CacheInterface $cache;

    public function __construct(
        TemporaryCacheFactory $cacheFactory,
    ) {
        $this->cache = $cacheFactory->createCache();
    }

    protected function supports(string $attribute, $subject): bool
    {
        return $subject instanceof Collection;
    }

    #[\Override]
    public function supportsType(string $subjectType): bool
    {
        return is_a($subjectType, Collection::class, true);
    }

    /**
     * @param Collection $subject
     */
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        return $this->cache->get(sprintf('%s_%s_%s', $attribute, $subject->getId(), spl_object_id($token)), fn (): bool => $this->doVote($attribute, $subject, $token));
    }

    private function doVote(string $attribute, Collection $subject, TokenInterface $token): bool
    {
        if ($this->tokenHasScope($token, $attribute, self::SCOPE_PREFIX)) {
            return true;
        }

        if (null !== $storyAsset = $subject->getStoryAsset()) {
            if (null !== $storyAttribute = $this->getStoryAssetAttribute($attribute)) {
                return $this->security->isGranted($storyAttribute, $storyAsset);
            }
        }

        $workspace = $subject->getWorkspace();
        if (!$this->security->isGranted(AbstractVoter::READ, $workspace)) {
            return false;
        }

        $user = $token->getUser();
        $userId = $user instanceof JwtUser ? $user->getId() : false;
        $isWorkspaceOwnerFast = fn (): bool => $userId && $workspace->getOwnerId() === $userId;
        $isWorkspaceOwnerSlow = fn (
        ): bool => $this->security->isGranted(AbstractVoter::OWNER, $workspace);
        $isCreator = fn (
        ): bool => $userId && $subject->getOwnerId() === $userId || $workspace->getOwnerId() === $userId;
        $isOwnerSlow = fn (
        ): bool => $this->security->isGranted(AbstractVoter::OWNER, $subject);

        return match ($attribute) {
            AbstractVoter::CREATE => $isWorkspaceOwnerFast()
                || (
                    null !== $subject->getParent()
                        ? $this->hasAcl([
                            PermissionInterface::CREATE,
                        ], $subject->getParent(), $token)
                        : $this->security->isGranted(WorkspaceVoter::CREATE_COLLECTION, $workspace)
                )
                || $this->parentIsGranted($attribute, $subject)
                || $isWorkspaceOwnerSlow()
                // Not the collection itself: its creator sets its owner (ownerId)
                || $this->parentIsGranted(AbstractVoter::OWNER, $subject)
            ,
            // View collection name but not necessary its assets
            AbstractVoter::READ => (!$subject->isDeleted() || $this->security->isGranted(AbstractVoter::DELETE, $subject))
                && (
                    $isCreator()
                    || $subject->getPrivacy() >= WorkspaceItemPrivacyInterface::PUBLIC
                    || ($userId && $subject->getPrivacy() >= WorkspaceItemPrivacyInterface::PRIVATE_IN_WORKSPACE)
                    || $this->hasAcl([
                        PermissionInterface::VIEW,
                        PermissionInterface::OWNER,
                    ], $subject, $token)
                    || $this->parentIsGranted($attribute, $subject)
                    || $isWorkspaceOwnerSlow()
                    || $isOwnerSlow()
                )
            ,
            // A private (or private in workspace) collection lists its name, not its assets
            AssetContainerVoterInterface::ASSET_VIEW => (!$subject->isDeleted() || $this->security->isGranted(AbstractVoter::DELETE, $subject))
                && (
                    $isCreator()
                    || $subject->getPrivacy() >= WorkspaceItemPrivacyInterface::PUBLIC
                    || ($userId && in_array($subject->getPrivacy(), [
                        WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE,
                        WorkspaceItemPrivacyInterface::PUBLIC_FOR_USERS,
                    ], true))
                    || $this->parentIsGranted($attribute, $subject)
                    || $this->hasAcl([
                        PermissionInterface::VIEW,
                        PermissionInterface::CHILD_VIEW,
                        PermissionInterface::CHILD_OWNER,
                        PermissionInterface::OWNER,
                    ], $subject, $token)
                )
            ,
            AbstractVoter::EDIT => $isCreator()
                || $isWorkspaceOwnerFast()
                || $this->hasAcl([
                    PermissionInterface::EDIT,
                    PermissionInterface::OWNER,
                ], $subject, $token)
                || $this->parentIsGranted($attribute, $subject)
                || $isWorkspaceOwnerSlow()
            ,
            AbstractVoter::DELETE => $isCreator()
                || $isWorkspaceOwnerFast()
                || $this->hasAcl([
                    PermissionInterface::DELETE,
                    PermissionInterface::OWNER,
                ], $subject, $token)
                || $this->parentIsGranted($attribute, $subject)
                || $isWorkspaceOwnerSlow()
            ,
            AbstractVoter::OWNER => $isCreator()
                || $isWorkspaceOwnerFast()
                || $this->hasAcl(PermissionInterface::OWNER, $subject, $token)
                || $this->parentIsGranted($attribute, $subject)
                || $isWorkspaceOwnerSlow()
            ,
            AssetContainerVoterInterface::ASSET_QUARANTINE => $isWorkspaceOwnerFast()
                || $this->hasMetadata(DataboxExtraPermissionInterface::PERM_QUARANTINE, $subject, $token)
                || $this->parentIsGranted($attribute, $subject)
                || $isWorkspaceOwnerSlow()
            ,
            AssetContainerVoterInterface::ASSET_QUARANTINE_BYPASS => $isWorkspaceOwnerFast()
                || $this->hasMetadata(DataboxExtraPermissionInterface::PERM_QUARANTINE_BY_PASS, $subject, $token)
                || $this->parentIsGranted($attribute, $subject)
                || $isWorkspaceOwnerSlow()
            ,
            AssetContainerVoterInterface::ASSET_DISCUSSION_READ => $isWorkspaceOwnerFast()
                || $this->hasAcl(PermissionInterface::OWNER, $subject, $token)
                || $this->hasMetadata(DataboxExtraPermissionInterface::PERM_DISCUSSION_READ, $subject, $token)
                || $this->parentIsGranted($attribute, $subject)
                || $isWorkspaceOwnerSlow()
            ,
            AssetContainerVoterInterface::ASSET_DISCUSSION_POST => $isWorkspaceOwnerFast()
                || $this->hasAcl(PermissionInterface::OWNER, $subject, $token)
                || $this->hasMetadata(DataboxExtraPermissionInterface::PERM_DISCUSSION_POST, $subject, $token)
                || $this->parentIsGranted($attribute, $subject)
                || $isWorkspaceOwnerSlow()
            ,
            AssetContainerVoterInterface::ASSET_CREATE => $isWorkspaceOwnerFast()
                || $this->hasAcl(PermissionInterface::CHILD_CREATE, $subject, $token, ownershipGrants: false)
                || $this->parentIsGranted($attribute, $subject)
                || $isWorkspaceOwnerSlow()
            ,
            AssetContainerVoterInterface::ASSET_EDIT_ATTRIBUTES => $isWorkspaceOwnerFast()
                || $this->hasAcl([
                    PermissionInterface::CHILD_EDIT,
                    PermissionInterface::CHILD_OWNER,
                ], $subject, $token)
                || $this->parentIsGranted($attribute, $subject)
                || $isOwnerSlow()
            ,
            AssetContainerVoterInterface::ASSET_EDIT => $isCreator()
                || $this->hasAcl([
                    PermissionInterface::CHILD_OPERATOR,
                    PermissionInterface::CHILD_OWNER,
                ], $subject, $token)
                || $this->parentIsGranted($attribute, $subject)
                || $isOwnerSlow(),
            // Edit permissions and object privacy
            AbstractVoter::EDIT_PERMISSIONS => $isWorkspaceOwnerFast()
                || (
                    $this->security->isGranted(AbstractVoter::OWNER, $subject)
                    && (
                        $this->hasMetadata(DataboxExtraPermissionInterface::PERM_EDIT_PERMISSIONS, $subject, $token)
                        || $this->hasMetadata(DataboxExtraPermissionInterface::PERM_EDIT_PERMISSIONS, $subject->getWorkspace(), $token)
                    )
                )
                || $this->parentIsGranted($attribute, $subject)
                || $isWorkspaceOwnerSlow()
            ,

            AssetContainerVoterInterface::ASSET_SHARE => $this->hasAcl([
                PermissionInterface::CHILD_SHARE,
            ], $subject, $token)
                || $this->parentIsGranted($attribute, $subject),

            AssetContainerVoterInterface::ASSET_DELETE => $isCreator()
                || $isWorkspaceOwnerFast()
                || $this->hasAcl([
                    PermissionInterface::DELETE,
                    PermissionInterface::CHILD_DELETE,
                    PermissionInterface::CHILD_OWNER,
                    PermissionInterface::OWNER,
                ], $subject, $token)
                || $this->parentIsGranted($attribute, $subject)
                || $isWorkspaceOwnerSlow(),

            AssetContainerVoterInterface::ASSET_OWNER => $isCreator()
                || $isWorkspaceOwnerFast()
                || $this->hasAcl([
                    PermissionInterface::CHILD_OWNER,
                    PermissionInterface::OWNER,
                ], $subject, $token)
                || $this->parentIsGranted($attribute, $subject)
                || $isWorkspaceOwnerSlow(),

            AssetContainerVoterInterface::ASSET_EDIT_PERMISSIONS => $isWorkspaceOwnerFast()
                || $this->hasMetadata(DataboxExtraPermissionInterface::PERM_EDIT_PERMISSIONS, $subject, $token)
                || $this->parentIsGranted($attribute, $subject)
                || $isWorkspaceOwnerSlow(),
            default => false,
        };
    }

    /**
     * A story's hidden collection is secret and carries no ACL of its own:
     * reading and editing its content is governed by the story asset.
     */
    private function getStoryAssetAttribute(string $attribute): ?string
    {
        return match ($attribute) {
            AbstractVoter::READ => AbstractVoter::READ,
            AbstractVoter::EDIT,
            AssetContainerVoterInterface::ASSET_CREATE,
            AssetContainerVoterInterface::ASSET_DELETE => AbstractVoter::EDIT,
            default => null,
        };
    }

    private function parentIsGranted(mixed $attribute, Collection $subject): bool
    {
        return null !== $subject->getParent() && $this->security->isGranted($attribute, $subject->getParent());
    }
}
