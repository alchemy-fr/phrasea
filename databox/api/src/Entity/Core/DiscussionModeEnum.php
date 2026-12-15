<?php

declare(strict_types=1);

namespace App\Entity\Core;

/**
 * Who may read and post in the discussions of the assets of a workspace.
 */
enum DiscussionModeEnum: string
{
    // No discussion: threads are kept, but nobody reads or posts in them
    case Disabled = 'disabled';

    // Whoever reads the asset reads and posts in its discussion
    case Open = 'open';

    // Reading and posting require the extra permissions DataboxExtraPermissionInterface::PERM_DISCUSSION_*
    case Restricted = 'restricted';

    /**
     * @return array<string, self>
     */
    public static function getChoices(): array
    {
        $choices = [];
        foreach (self::cases() as $case) {
            $choices[$case->name] = $case;
        }

        return $choices;
    }
}
