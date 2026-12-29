<?php

declare(strict_types=1);

namespace App\Automation\Export;

use League\Flysystem\Ftp\ConnectionProvider;
use League\Flysystem\Ftp\FtpConnectionOptions;
use League\Flysystem\Ftp\FtpConnectionProvider;

/**
 * Connects to the address RemoteHostGuard allows for the host, checked at each connection:
 * building the filesystem reaches nothing.
 */
final readonly class GuardedFtpConnectionProvider implements ConnectionProvider
{
    public function __construct(
        private RemoteHostGuard $hostGuard,
        private ConnectionProvider $provider = new FtpConnectionProvider(),
    ) {
    }

    public function createConnection(FtpConnectionOptions $options)
    {
        return $this->provider->createConnection(new FtpConnectionOptions(
            $this->hostGuard->resolve($options->host()),
            $options->root(),
            $options->username(),
            $options->password(),
            $options->port(),
            $options->ssl(),
            $options->timeout(),
            $options->utf8(),
            $options->passive(),
            $options->transferMode(),
            $options->systemType(),
            $options->ignorePassiveAddress(),
            $options->timestampsOnUnixListingsEnabled(),
            $options->recurseManually(),
            $options->useRawListOptions(),
        ));
    }
}
