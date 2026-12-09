<?php

declare(strict_types=1);

namespace App\Integration\Core\RemoteInbox;

use ApiPlatform\Validator\Exception\ValidationException;
use App\Automation\Export\RemoteDestinationConfig;
use App\Automation\Export\RemoteFilesystemFactory;
use App\Integration\IntegrationConfig;
use App\Security\Secrets\SecretKeyUnavailableException;
use Aws\Exception\AwsException;
use League\Flysystem\FilesystemOperator;
use phpseclib3\Exception\ConnectionClosedException;
use phpseclib3\Exception\TimeoutException;

/**
 * The filesystem of the server of a remote inbox.
 */
final readonly class RemoteInboxConnector
{
    public function __construct(
        private RemoteFilesystemFactory $filesystemFactory,
    ) {
    }

    /**
     * The connection is lazy: nothing is reached before the first operation.
     *
     * @throws SecretKeyUnavailableException in the API, when the configuration refers to a secret
     * @throws ValidationException           when the configuration of the server is invalid
     * @throws \InvalidArgumentException     when the configuration of the server is incomplete
     */
    public function createFilesystem(IntegrationConfig $config): FilesystemOperator
    {
        $source = $config['source'] ?? [];
        foreach (RemoteDestinationConfig::SECRET_FIELDS as $field) {
            [$protocol, $key] = explode('.', $field, 2);
            if (is_string($source[$protocol][$key] ?? null)) {
                $source[$protocol][$key] = $config->resolveNestedReferences($source[$protocol][$key]);
            }
        }

        return $this->filesystemFactory->create(RemoteDestinationConfig::validate($source));
    }

    /**
     * @return string|null the error when the server itself cannot be used (connection,
     *                     authentication…), which retrying later may fix
     */
    public static function getServerError(\Throwable $e): ?string
    {
        return RemoteDestinationConfig::getDestinationError($e);
    }

    /**
     * An error which retrying later may fix: the server is unavailable, or answers with a
     * server error (S3 5xx), or the connection broke.
     */
    public static function isTransient(\Throwable $e): bool
    {
        if (null !== self::getServerError($e)) {
            return true;
        }

        for ($cause = $e; null !== $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof AwsException && ($cause->getStatusCode() ?? 0) >= 500) {
                return true;
            }
            if ($cause instanceof ConnectionClosedException || $cause instanceof TimeoutException) {
                return true;
            }
        }

        return false;
    }
}
