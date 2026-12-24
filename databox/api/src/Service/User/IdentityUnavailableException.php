<?php

declare(strict_types=1);

namespace App\Service\User;

/**
 * The identity provider could not tell who a user or a group is.
 */
final class IdentityUnavailableException extends \RuntimeException
{
}
