<?php

declare(strict_types=1);

namespace App\Security\Voter;

use Alchemy\AuthBundle\Security\JwtUser;
use App\Entity\SavedSearch\RecentSearch;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Vote;

/**
 * The search history is personal: only its owner reads or deletes its entries.
 */
class RecentSearchVoter extends AbstractVoter
{
    protected function supports(string $attribute, $subject): bool
    {
        return $subject instanceof RecentSearch;
    }

    #[\Override]
    public function supportsType(string $subjectType): bool
    {
        return is_a($subjectType, RecentSearch::class, true);
    }

    /**
     * @param RecentSearch $subject
     */
    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?Vote $vote = null): bool
    {
        $user = $token->getUser();
        $isOwner = $user instanceof JwtUser && $subject->getOwnerId() === $user->getId();

        return match ($attribute) {
            self::READ, self::DELETE => $isOwner,
            default => false,
        };
    }
}
