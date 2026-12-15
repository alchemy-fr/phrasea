<?php

declare(strict_types=1);

namespace App\Security\Voter;

use Alchemy\AuthBundle\Security\JwtUser;
use App\Entity\Core\Asset;
use App\Entity\Discussion\Thread;
use App\Service\Discussion\DiscussionManager;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;

class ThreadVoter extends AbstractVoter
{
    public function __construct(
        private readonly DiscussionManager $discussionManager,
    ) {
    }

    protected function supports(string $attribute, $subject): bool
    {
        return $subject instanceof Thread;
    }

    #[\Override]
    public function supportsType(string $subjectType): bool
    {
        return is_a($subjectType, Thread::class, true);
    }

    /**
     * @param Thread $subject
     */
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $object = $this->discussionManager->getThreadObject($subject);

        if ($object instanceof Asset) {
            return match ($attribute) {
                self::READ => $this->security->isGranted(AssetVoter::DISCUSSION_READ, $object),
                // Post in the thread, or edit and delete one's own messages
                self::EDIT => $this->security->isGranted(AssetVoter::DISCUSSION_POST, $object),
                default => false,
            };
        }

        return match ($attribute) {
            self::READ, self::EDIT => $token->getUser() instanceof JwtUser
                && $this->security->isGranted(self::READ, $object),
            default => false,
        };
    }
}
