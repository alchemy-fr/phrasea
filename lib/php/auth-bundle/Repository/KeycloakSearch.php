<?php

declare(strict_types=1);

namespace Alchemy\AuthBundle\Repository;

/**
 * The "search" parameter of the Keycloak users admin API matches each word
 * (split on spaces, all of them required) as a prefix of the username, e-mail,
 * first or last name: "*" is a wildcard and a quoted word ("…") an exact match.
 */
final class KeycloakSearch
{
    /**
     * Turns each word of $query into an infix match ("*word*"), leaving the
     * words already written with the Keycloak syntax ("*", "…") untouched.
     */
    public static function infix(string $query): ?string
    {
        $words = preg_split('/\s+/', trim($query), -1, PREG_SPLIT_NO_EMPTY);
        if (empty($words)) {
            return null;
        }

        return implode(' ', array_map(static function (string $word): string {
            if (str_contains($word, '*')) {
                return $word;
            }

            if (strlen($word) >= 2 && str_starts_with($word, '"') && str_ends_with($word, '"')) {
                return $word;
            }

            return '*'.$word.'*';
        }, $words));
    }
}
