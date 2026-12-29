<?php

declare(strict_types=1);

namespace App\Automation\Export;

use League\Flysystem\PhpseclibV3\ConnectionProvider;
use phpseclib3\Net\SFTP;

/**
 * Connects to the address RemoteHostGuard allows for the host, checked when the connection is
 * first asked for: building the filesystem reaches nothing.
 */
final class GuardedSftpConnectionProvider implements ConnectionProvider
{
    private ?ConnectionProvider $provider = null;

    /**
     * @param \Closure(string): ConnectionProvider $createProvider the provider of the connection to this address
     */
    public function __construct(
        private readonly RemoteHostGuard $hostGuard,
        private readonly string $host,
        private readonly \Closure $createProvider,
    ) {
    }

    public function provideConnection(): SFTP
    {
        $this->provider ??= ($this->createProvider)($this->hostGuard->resolve($this->host));

        return $this->provider->provideConnection();
    }

    public function disconnect(): void
    {
        if (null !== $this->provider && method_exists($this->provider, 'disconnect')) {
            $this->provider->disconnect();
        }
    }
}
