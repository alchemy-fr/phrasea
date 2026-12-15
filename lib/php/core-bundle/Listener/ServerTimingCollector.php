<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Listener;

use Symfony\Contracts\Service\ResetInterface;

/**
 * Durations spent in a backend (Elasticsearch, SQL…) during the current request, sent back in the
 * Server-Timing header and in the slow request log by ServerTimingListener.
 *
 * Only the main HTTP request is recorded, and only with SERVER_TIMING_ENABLED: ServerTimingListener
 * starts and stops the recording around it. The timers check isRecording() before measuring
 * anything, so that nothing is timed outside of it (workers, commands).
 */
final class ServerTimingCollector implements ResetInterface
{
    /**
     * @var array<string, array{dur: float, count: int, desc: ?string}>
     */
    private array $entries = [];

    private bool $recording = false;

    /**
     * Also clears the entries left by what ran before in the same process.
     */
    public function start(): void
    {
        $this->entries = [];
        $this->recording = true;
    }

    public function stop(): void
    {
        $this->recording = false;
    }

    public function isRecording(): bool
    {
        return $this->recording;
    }

    /**
     * @param string|null $desc what is counted, e.g. "queries" for `desc="3 queries"` (no count without it)
     */
    public function add(string $name, float $ms, ?string $desc = null): void
    {
        $entry = $this->entries[$name] ?? ['dur' => 0.0, 'count' => 0, 'desc' => null];
        $entry['dur'] += $ms;
        ++$entry['count'];
        $entry['desc'] = $desc ?? $entry['desc'];

        $this->entries[$name] = $entry;
    }

    /**
     * @return array<string, array{dur: float, count: int, desc: ?string}>
     */
    public function getEntries(): array
    {
        return $this->entries;
    }

    public function reset(): void
    {
        $this->entries = [];
        $this->recording = false;
    }
}
