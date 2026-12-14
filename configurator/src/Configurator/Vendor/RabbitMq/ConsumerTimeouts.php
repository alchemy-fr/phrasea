<?php

declare(strict_types=1);

namespace App\Configurator\Vendor\RabbitMq;

/**
 * Delivery acknowledgement timeouts (RabbitMQ "consumer-timeout") of the queues of each application.
 *
 * A message not acknowledged within the timeout of its queue is redelivered: a timeout must cover the
 * longest handling of the messages its queue carries. Every new transport gets its default here,
 * otherwise the catch-all of its application applies.
 */
final readonly class ConsumerTimeouts
{
    public const string ENV_VAR = 'RABBITMQ_CONSUMER_TIMEOUTS';

    /**
     * Key of the catch-all timeout, applied to the queues not listed.
     */
    public const string ANY_QUEUE = '*';

    /**
     * Seconds, per application and queue.
     */
    public const array DEFAULTS = [
        'databox' => [
            self::ANY_QUEUE => 60,
            'p1' => 60,
            'p2' => 60,
            'bulk' => 3600,
            'heavy' => 14400,
            'bulk_heavy' => 14400,
            'heavy_low' => 14400,
            'bulk_heavy_low' => 14400,
            'task' => 86400,
        ],
        'expose' => [
            self::ANY_QUEUE => 600,
            'p1' => 600,
        ],
        'uploader' => [
            self::ANY_QUEUE => 600,
            'p1' => 600,
            'p2' => 1800,
            'p3' => 3600,
        ],
    ];

    /**
     * @var array<string, array<string, int>>
     */
    private array $timeouts;

    /**
     * @param string|null $overrides entries separated by spaces: "<application>/<queue>=<seconds>",
     *                               "<application>/*=<seconds>" for the catch-all, 0 for no timeout set
     */
    public function __construct(?string $overrides = null)
    {
        $timeouts = self::DEFAULTS;
        foreach (self::parse($overrides ?? '') as [$application, $queue, $seconds]) {
            $timeouts[$application][$queue] = $seconds;
        }

        $this->timeouts = $timeouts;
    }

    public static function fromEnv(): self
    {
        $value = getenv(self::ENV_VAR);

        return new self(false === $value ? null : $value);
    }

    /**
     * @return array<string, int> seconds per queue name, self::ANY_QUEUE for the catch-all
     */
    public function forApplication(string $application): array
    {
        if (!isset($this->timeouts[$application])) {
            throw new \InvalidArgumentException(sprintf('No RabbitMQ consumer timeouts for unknown application "%s".', $application));
        }

        return array_filter($this->timeouts[$application], static fn (int $seconds): bool => $seconds > 0);
    }

    /**
     * @return list<array{string, string, int}>
     */
    private static function parse(string $overrides): array
    {
        $entries = [];
        foreach (preg_split('/\s+/', trim($overrides), -1, PREG_SPLIT_NO_EMPTY) as $entry) {
            if (1 !== preg_match('#^([^/=]+)/([^/=]+)=(\d+)$#', $entry, $matches)) {
                throw new \InvalidArgumentException(sprintf('Invalid %s entry "%s": expected "<application>/<queue>=<seconds>" (seconds as a non-negative integer, "*" as queue for the catch-all).', self::ENV_VAR, $entry));
            }

            [, $application, $queue, $seconds] = $matches;
            if (!isset(self::DEFAULTS[$application])) {
                throw new \InvalidArgumentException(sprintf('Invalid %s entry "%s": unknown application "%s" (expected one of: %s).', self::ENV_VAR, $entry, $application, implode(', ', array_keys(self::DEFAULTS))));
            }

            $entries[] = [$application, $queue, (int) $seconds];
        }

        return $entries;
    }
}
