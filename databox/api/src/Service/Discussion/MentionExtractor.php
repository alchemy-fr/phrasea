<?php

declare(strict_types=1);

namespace App\Service\Discussion;

use Alchemy\AuthBundle\Repository\UserRepositoryInterface;

final readonly class MentionExtractor
{
    public function __construct(
        private UserRepositoryInterface $userRepository,
    ) {
    }

    /**
     * @return string[] the usernames of the mentioned users
     */
    public function extractMentions(string $text): array
    {
        if (0 === preg_match_all('#@\[[^]]+]\(([^)]+)\)#', $text, $matches)) {
            return [];
        }

        return array_map(fn (array $u): string => $u['username'], $this->userRepository->getUsersByIds($matches[1]));
    }
}
