<?php

declare(strict_types=1);

namespace App\Integration\Core\RemoteInbox;

/**
 * The server of a remote inbox cannot be reached or used (connection, authentication, host
 * key, bucket…): its owner is told, and the integration is disabled after too many of them.
 */
final class RemoteInboxUnavailableException extends \RuntimeException
{
}
