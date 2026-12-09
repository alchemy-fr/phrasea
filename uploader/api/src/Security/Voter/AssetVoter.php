<?php

declare(strict_types=1);

namespace App\Security\Voter;

use Alchemy\AuthBundle\Security\JwtUser;
use App\Entity\Asset;
use App\Security\Authentication\AssetToken;
use App\Security\UploadLinkUser;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * @extends Voter<string, Asset>
 */
class AssetVoter extends Voter
{
    final public const string ACK = 'ACK';
    final public const string DELETE = 'DELETE';
    final public const string DOWNLOAD = 'DOWNLOAD';
    final public const string READ_METADATA = 'READ_META';

    public function __construct(private readonly Security $security)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject instanceof Asset;
    }

    /**
     * @param Asset $subject
     */
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if (self::DELETE === $attribute) {
            $user = $token->getUser();
            if ($subject->isCommitted()) {
                return false;
            }
            if ($user instanceof UploadLinkUser) {
                return $subject->getUploadLink()?->getId() === $user->getLinkId();
            }

            return $user instanceof JwtUser
                && null === $subject->getUploadLink()
                && $user->getId() === $subject->getUserId();
        }

        if (null === $subject->getToken()) {
            return false;
        }

        if ($this->security->isGranted(JwtUser::ROLE_ADMIN)) {
            return true;
        }

        if ($token instanceof AssetToken) {
            switch ($attribute) {
                case self::DOWNLOAD:
                case self::READ_METADATA:
                case self::ACK:
                    if ($token->getAccessToken() === $subject->getToken()) {
                        return true;
                    }
                    break;
            }
        }

        return false;
    }
}
