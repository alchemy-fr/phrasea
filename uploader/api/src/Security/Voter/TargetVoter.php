<?php

declare(strict_types=1);

namespace App\Security\Voter;

use Alchemy\AuthBundle\Security\JwtUser;
use App\Entity\Target;
use App\Security\UploadLinkUser;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * @extends Voter<string, Target>
 */
class TargetVoter extends Voter
{
    final public const string READ = 'READ';
    final public const string UPLOAD = 'UPLOAD';

    public function __construct(private readonly Security $security)
    {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return $subject instanceof Target;
    }

    /**
     * @param Target $subject
     */
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        if ($this->security->isGranted(JwtUser::ROLE_ADMIN)) {
            return true;
        }

        $user = $token->getUser();
        if ($user instanceof UploadLinkUser) {
            if ($user->getTargetId() !== $subject->getId()) {
                return false;
            }

            return match ($attribute) {
                self::UPLOAD => $subject->isEnabled(),
                self::READ => true,
                default => false,
            };
        }

        $groups = [];
        if ($user instanceof JwtUser) {
            $groups = $user->getGroups();
        }

        return match ($attribute) {
            self::UPLOAD => $subject->isEnabled() && $subject->isAllowedFor($groups),
            self::READ => $subject->isAllowedFor($groups),
            default => false,
        };
    }
}
