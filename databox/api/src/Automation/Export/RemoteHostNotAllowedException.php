<?php

declare(strict_types=1);

namespace App\Automation\Export;

/**
 * The host of a remote server is out of reach of the platform (see RemoteHostGuard).
 */
final class RemoteHostNotAllowedException extends \RuntimeException
{
}
