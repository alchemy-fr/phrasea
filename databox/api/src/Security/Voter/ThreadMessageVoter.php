<?php

declare(strict_types=1);

namespace App\Security\Voter;

use Alchemy\AuthBundle\Security\JwtUser;
use App\Entity\Discussion\Message;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;

class ThreadMessageVoter extends AbstractVoter
{
    protected function supports(string $attribute, $subject): bool
    {
        return $subject instanceof Message;
    }

    #[\Override]
    public function supportsType(string $subjectType): bool
    {
        return is_a($subjectType, Message::class, true);
    }

    /**
     * @param Message $subject
     */
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        switch ($attribute) {
            case self::READ:
                return $this->security->isGranted(self::READ, $subject->getThread());
            case self::EDIT:
            case self::DELETE:
                $user = $token->getUser();

                return $user instanceof JwtUser
                    && $subject->getAuthorId() === $user->getId()
                    && $this->security->isGranted(self::EDIT, $subject->getThread());
        }

        return false;
    }
}
