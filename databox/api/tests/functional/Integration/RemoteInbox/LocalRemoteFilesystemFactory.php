<?php

declare(strict_types=1);

namespace App\Tests\Functional\Integration\RemoteInbox;

use App\Automation\Export\RemoteFilesystemFactory;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\Local\LocalFilesystemAdapter;

/**
 * The server of a remote inbox whose host ends with LOCAL_HOST_SUFFIX is the local directory
 * given as its root: any other host is reached for real.
 */
class LocalRemoteFilesystemFactory extends RemoteFilesystemFactory
{
    public const string LOCAL_HOST_SUFFIX = '.local-inbox.test';

    /**
     * The connections opened to a local server.
     */
    public static int $connections = 0;

    /**
     * @param array<string, mixed> $options
     */
    protected function createAdapter(?string $protocol, array $options): FilesystemAdapter
    {
        $host = (string) ($options['host'] ?? '');
        if (str_ends_with($host, self::LOCAL_HOST_SUFFIX)) {
            ++self::$connections;

            return new LocalFilesystemAdapter((string) $options['root']);
        }

        return parent::createAdapter($protocol, $options);
    }
}
