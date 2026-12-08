<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Util;

/**
 * Hashes the passwords stored outside of the Symfony password hashers (shares,
 * publications), which are not services and cannot be injected into entities.
 */
final class PasswordUtil
{
    /**
     * Lowers the bcrypt cost, for the test suites only: password_verify()
     * accepts a hash whatever its cost, so the hashes made in production stay
     * valid.
     */
    public const string COST_ENV = 'PASSWORD_HASH_COST';

    public static function hash(string $password): string
    {
        $cost = $_SERVER[self::COST_ENV] ?? $_ENV[self::COST_ENV] ?? getenv(self::COST_ENV);
        if (!is_numeric($cost)) {
            return password_hash($password, PASSWORD_DEFAULT);
        }

        return password_hash($password, PASSWORD_DEFAULT, ['cost' => (int) $cost]);
    }
}
