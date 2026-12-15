<?php

declare(strict_types=1);

namespace App\Security\Voter;

use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AuthBundle\Security\JwtUser;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetStatusEnum;
use App\Entity\Core\DiscussionModeEnum;
use App\Entity\Core\WorkspaceItemPrivacyInterface;
use App\Security\AssetAttributeFilterChecker;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Contracts\Service\Attribute\Required;

class AssetVoter extends AbstractVoter
{
    final public const string EDIT_ATTRIBUTES = 'EDIT_ATTRIBUTES';
    final public const string SHARE = 'SHARE';
    final public const string QUARANTINE = 'QUARANTINE';
    final public const string QUARANTINE_BYPASS = 'QUARANTINE_BYPASS';
    final public const string DISCUSSION_READ = 'DISCUSSION_READ';
    final public const string DISCUSSION_POST = 'DISCUSSION_POST';

    final public const string SCOPE_PREFIX = 'asset:';

    private AssetAttributeFilterChecker $attributeFilterChecker;

    #[Required]
    public function setAttributeFilterChecker(AssetAttributeFilterChecker $attributeFilterChecker): void
    {
        $this->attributeFilterChecker = $attributeFilterChecker;
    }

    /**
     * @return array<string, string[]>
     */
    #[\Override]
    protected function getScopeHierarchy(): array
    {
        return array_merge(parent::getScopeHierarchy(), [
            self::EDIT_ATTRIBUTES => [self::EDIT],
            self::EDIT => [self::OWNER],
        ]);
    }

    protected function supports(string $attribute, $subject): bool
    {
        return $subject instanceof Asset;
    }

    #[\Override]
    public function supportsType(string $subjectType): bool
    {
        return is_a($subjectType, Asset::class, true);
    }

    /**
     * @param Asset $subject
     */
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if ($this->tokenHasScope($token, $attribute, self::SCOPE_PREFIX)) {
            return true;
        }

        $user = $token->getUser();

        // An asset hidden by the attribute filter rules can be neither read nor acted upon, whatever
        // the role, as in the asset search, except for the admins: AdminVoter grants them anyway.
        // CREATE votes on an asset being created, whose values are not stored yet.
        return $this->computeGranted($attribute, $subject, $token)
            && (AbstractVoter::CREATE === $attribute || $this->attributeFilterChecker->isReadable(
                $subject,
                $user instanceof JwtUser ? $user->getId() : null,
                $user instanceof JwtUser ? $user->getGroups() : [],
            ));
    }

    /**
     * The permissions on the asset, before its attribute filter rules.
     */
    private function computeGranted(string $attribute, Asset $subject, TokenInterface $token): bool
    {
        $workspace = $subject->getWorkspace();
        if (!$workspace || !$this->security->isGranted(self::READ, $workspace)) {
            return false;
        }

        $user = $token->getUser();
        $userId = $user instanceof JwtUser ? $user->getId() : false;
        $isWorkspaceOwnerFast = fn (): bool => $userId && $workspace->getOwnerId() === $userId;
        $isWorkspaceOwnerSlow = fn (): bool => $this->security->isGranted(AbstractVoter::OWNER, $workspace);
        $isOwner = fn (): bool => $userId && $subject->getOwnerId() === $userId;

        return match ($attribute) {
            AbstractVoter::CREATE => $isWorkspaceOwnerFast()
                || $this->voteOnContainer($subject, AssetContainerVoterInterface::ASSET_CREATE)
                || $isWorkspaceOwnerSlow(),
            AbstractVoter::READ => (!$subject->isDeleted() || $this->security->isGranted(self::DELETE, $subject))
                && (AssetStatusEnum::Accepted === $subject->getStatus() || $this->security->isGranted(self::QUARANTINE, $subject))
                && (
                    $isOwner()
                    || $isWorkspaceOwnerFast()
                    || $subject->getPrivacy() >= WorkspaceItemPrivacyInterface::PUBLIC
                    || ($userId && $subject->getPrivacy() >= WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE)
                    || $this->hasAcl([
                        PermissionInterface::VIEW,
                        PermissionInterface::OWNER,
                    ], $subject, $token)
                    || $this->security->isGranted(AssetContainerVoterInterface::ASSET_VIEW, $workspace)
                    || $this->collectionGrantsAccess($subject, $token)
                    || $isWorkspaceOwnerSlow()
                ),
            self::EDIT_ATTRIBUTES => $isOwner()
                || $isWorkspaceOwnerFast()
                || $this->hasAcl([
                    PermissionInterface::EDIT,
                    PermissionInterface::OWNER,
                ], $subject, $token)
                || $this->voteOnCollectionOrWorkspace($subject, AssetContainerVoterInterface::ASSET_EDIT_ATTRIBUTES)
                || $isWorkspaceOwnerSlow(),
            AbstractVoter::EDIT => $isOwner()
                || $isWorkspaceOwnerFast()
                || $this->hasAcl([
                    PermissionInterface::OPERATOR,
                    PermissionInterface::OWNER,
                ], $subject, $token)
                || $this->voteOnCollectionOrWorkspace($subject, AssetContainerVoterInterface::ASSET_EDIT)
                || $isWorkspaceOwnerSlow(),
            self::SHARE => $isWorkspaceOwnerFast()
                || $this->hasAcl(PermissionInterface::SHARE, $subject, $token)
                || $this->voteOnCollectionOrWorkspace($subject, AssetContainerVoterInterface::ASSET_SHARE)
                || $isWorkspaceOwnerSlow(),
            AbstractVoter::DELETE => $isOwner()
                || $isWorkspaceOwnerFast()
                || $this->hasAcl([
                    PermissionInterface::DELETE,
                    PermissionInterface::OWNER,
                ], $subject, $token)
                || $this->voteOnCollectionOrWorkspace($subject, AssetContainerVoterInterface::ASSET_DELETE)
                || $isWorkspaceOwnerSlow(),
            self::QUARANTINE => $isOwner()
                || $isWorkspaceOwnerFast()
                || $this->hasAcl([
                    PermissionInterface::OWNER,
                ], $subject, $token)
                || $this->hasMetadata(DataboxExtraPermissionInterface::PERM_QUARANTINE, $subject, $token)
                || $this->voteOnCollectionOrWorkspace($subject, AssetContainerVoterInterface::ASSET_QUARANTINE),
            self::QUARANTINE_BYPASS => $this->security->isGranted(self::QUARANTINE, $subject)
                && $this->voteOnCollectionOrWorkspace($subject, AssetContainerVoterInterface::ASSET_QUARANTINE_BYPASS),
            self::DISCUSSION_READ => $this->canDiscuss(
                $subject,
                $token,
                DataboxExtraPermissionInterface::PERM_DISCUSSION_READ,
                AssetContainerVoterInterface::ASSET_DISCUSSION_READ,
            ),
            self::DISCUSSION_POST => $this->canDiscuss(
                $subject,
                $token,
                DataboxExtraPermissionInterface::PERM_DISCUSSION_POST,
                AssetContainerVoterInterface::ASSET_DISCUSSION_POST,
            ) && $this->security->isGranted(self::DISCUSSION_READ, $subject),
            AbstractVoter::OWNER => $isOwner()
                || $isWorkspaceOwnerFast()
                || $this->hasAcl([
                    PermissionInterface::OWNER,
                ], $subject, $token)
                || $this->voteOnCollectionOrWorkspace($subject, AssetContainerVoterInterface::ASSET_OWNER)
                || $isWorkspaceOwnerSlow(),
            AbstractVoter::EDIT_PERMISSIONS => $isWorkspaceOwnerFast()
                || $this->security->isGranted(self::OWNER, $subject) && (
                    $this->hasMetadata(DataboxExtraPermissionInterface::PERM_EDIT_PERMISSIONS, $subject, $token)
                    || $this->voteOnCollectionOrWorkspace($subject, AssetContainerVoterInterface::ASSET_EDIT_PERMISSIONS)
                )
                || $isWorkspaceOwnerSlow(),
            default => false,
        };
    }

    /**
     * The discussion of an asset is reserved to the authenticated users reading the asset. In a
     * restricted workspace, they also need the extra permission, on the asset or on its workspace or
     * reference collection, unless they own the asset or its workspace.
     */
    private function canDiscuss(Asset $subject, TokenInterface $token, int $extraPermission, string $containerAttribute): bool
    {
        $workspace = $subject->getWorkspace();
        $user = $token->getUser();
        if (null === $workspace || !$user instanceof JwtUser) {
            return false;
        }

        $mode = $workspace->getDiscussionMode();
        if (DiscussionModeEnum::Disabled === $mode) {
            return false;
        }

        if (!$this->security->isGranted(self::READ, $subject)) {
            return false;
        }

        if (DiscussionModeEnum::Open === $mode) {
            return true;
        }

        $userId = $user->getId();

        return $subject->getOwnerId() === $userId
            || $workspace->getOwnerId() === $userId
            || $this->hasAcl(PermissionInterface::OWNER, $subject, $token)
            || $this->hasMetadata($extraPermission, $subject, $token)
            || $this->voteOnCollectionOrWorkspace($subject, $containerAttribute);
    }

    private function voteOnContainer(Asset $asset, string|int $attribute): bool
    {
        return $this->security->isGranted($attribute, $asset->getReferenceCollection() ?? $asset->getWorkspace());
    }

    private function voteOnCollectionOrWorkspace(Asset $asset, string|int $attribute): bool
    {
        if ($this->security->isGranted($attribute, $asset->getWorkspace())) {
            return true;
        }

        return $asset->getReferenceCollection() && $this->security->isGranted($attribute, $asset->getReferenceCollection());
    }

    private function collectionGrantsAccess(Asset $subject, TokenInterface $token): bool
    {
        $referenceCollection = $subject->getReferenceCollection();
        if (null !== $referenceCollection && $this->security->isGranted(AssetContainerVoterInterface::ASSET_VIEW, $referenceCollection)) {
            return true;
        }

        foreach ($subject->getCollections() as $collectionAsset) {
            $collection = $collectionAsset->getCollection();
            if (null !== $storyAsset = $collection->getStoryAsset()) {
                // The access given by a story leaves out the rules of the story, as in the search
                // (AssetPermissionComputer): only the rules of the member apply.
                if ($this->computeGranted(self::READ, $storyAsset, $token)) {
                    return true;
                }
            } elseif ($this->security->isGranted(AssetContainerVoterInterface::ASSET_VIEW, $collection)) {
                return true;
            }
        }

        return false;
    }
}
