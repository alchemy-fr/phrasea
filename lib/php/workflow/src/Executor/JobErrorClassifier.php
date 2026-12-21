<?php

declare(strict_types=1);

namespace Alchemy\Workflow\Executor;

use Alchemy\Workflow\Exception\JobRefusalExceptionInterface;
use Alchemy\Workflow\Exception\RetryableJobExceptionInterface;
use Alchemy\Workflow\Exception\UnrecoverableJobExceptionInterface;

/**
 * Walks the chain of previous exceptions: the first one with a verdict wins,
 * an error that none recognizes is final.
 *
 * The classes of the optional dependencies are named by strings: "instanceof" is false
 * for a class that does not exist, without loading anything.
 */
class JobErrorClassifier implements JobErrorClassifierInterface
{
    private const array FINAL_ERRORS = [
        UnrecoverableJobExceptionInterface::class,
        JobRefusalExceptionInterface::class,
        'Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface',
    ];

    private const array RETRYABLE_ERRORS = [
        RetryableJobExceptionInterface::class,
        'Symfony\Component\Messenger\Exception\RecoverableExceptionInterface',
        // e.g. "Could not connect to the AMQP server"
        'Symfony\Component\Messenger\Exception\TransportException',
        'AMQPConnectionException',
        'AMQPChannelException',
        // Deadlock, lock wait timeout, lost connection
        'Doctrine\DBAL\Exception\RetryableException',
        'Doctrine\DBAL\Exception\ConnectionException',
        'Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface',
        'Symfony\Contracts\HttpClient\Exception\ServerExceptionInterface',
        'Symfony\Component\Lock\Exception\LockConflictedException',
        'Symfony\Component\Lock\Exception\LockAcquiringException',
    ];

    private const string HTTP_CLIENT_ERROR = 'Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface';

    // The Flysystem exceptions carry the AWS error as their previous one
    private const string AWS_ERROR = 'Aws\Exception\AwsException';

    public function isRetryable(\Throwable $error): bool
    {
        for ($e = $error; null !== $e; $e = $e->getPrevious()) {
            if (null !== $verdict = $this->classify($e)) {
                return $verdict;
            }
        }

        return false;
    }

    /**
     * @return bool|null null when the exception tells nothing, so that its previous one decides
     */
    protected function classify(\Throwable $e): ?bool
    {
        foreach (self::FINAL_ERRORS as $class) {
            if ($e instanceof $class) {
                return false;
            }
        }

        foreach (self::RETRYABLE_ERRORS as $class) {
            if ($e instanceof $class) {
                return true;
            }
        }

        $httpClientError = self::HTTP_CLIENT_ERROR;
        if ($e instanceof $httpClientError) {
            try {
                return 429 === $e->getResponse()->getStatusCode();
            } catch (\Throwable) {
                return null;
            }
        }

        $awsError = self::AWS_ERROR;
        if ($e instanceof $awsError) {
            $statusCode = $e->getStatusCode();

            return $e->isConnectionError() || 429 === $statusCode || $statusCode >= 500;
        }

        return null;
    }
}
