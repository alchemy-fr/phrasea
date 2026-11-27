<?php

/*
 * Waits for RabbitMQ to accept a connection to the vhost of the worker, as its consumers open
 * it (php-amqp, its amqp.* ini settings included). Exits 1 after WORKER_RABBITMQ_WAIT_TIMEOUT
 * seconds.
 */

declare(strict_types=1);

$timeout = (int) (getenv('WORKER_RABBITMQ_WAIT_TIMEOUT') ?: 0);

$params = [];
foreach ([
    'host' => 'RABBITMQ_HOST',
    'port' => 'RABBITMQ_PORT',
    'login' => 'RABBITMQ_USER',
    'password' => 'RABBITMQ_PASSWORD',
    'vhost' => 'RABBITMQ_VHOST',
] as $param => $envName) {
    $value = getenv($envName);
    if (false === $value || '' === $value) {
        // Read from the Symfony .env files instead: let the consumers report what is missing.
        echo sprintf("%s is not set in the environment, RabbitMQ not waited for\n", $envName);
        exit(0);
    }
    $params[$param] = 'port' === $param ? (int) $value : $value;
}

$target = sprintf('vhost "%s" on %s:%d', $params['vhost'], $params['host'], $params['port']);
$start = time();
$deadline = $start + $timeout;
$lastReason = null;
$lastLog = 0;

while (true) {
    try {
        $connection = new AMQPConnection($params + ['connect_timeout' => max(1, min(5, $deadline - time()))]);
        $connection->connect();
        $connection->disconnect();
        echo sprintf("RabbitMQ accepts the %s (after %ds)\n", $target, time() - $start);
        exit(0);
    } catch (AMQPException $e) {
        $reason = $e->getMessage();
    }

    if (time() >= $deadline) {
        fwrite(STDERR, sprintf("RabbitMQ still refuses the %s after %ds (WORKER_RABBITMQ_WAIT_TIMEOUT): %s\n", $target, $timeout, $reason));
        exit(1);
    }

    if ($reason !== $lastReason || time() - $lastLog >= 30) {
        echo sprintf("Waiting for RabbitMQ to accept the %s: %s\n", $target, $reason);
        $lastReason = $reason;
        $lastLog = time();
    }
    sleep(2);
}
