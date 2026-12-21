<?php

declare(strict_types=1);

namespace App\OperationTask;

use Alchemy\CoreBundle\Pusher\PusherManager;
use App\Entity\Admin\OperationTask;
use App\Realtime\RealtimeChannel;
use Psr\Clock\ClockInterface;

/**
 * Signals the changes of a task on its realtime channel, once they are written in the
 * database: the client reads the task again through the API.
 *
 * The progress events are limited to one per second per task in this process, since
 * a task may advance thousands of times per second. This state is deliberately kept
 * between two messages (no ResetInterface): each asset of an ingestion is counted by
 * a different message.
 */
final class OperationTaskPusher
{
    public const string EVENT_STATUS = 'status';
    public const string EVENT_PROGRESS = 'progress';

    private const int PROGRESS_INTERVAL_MS = 1000;

    /**
     * Beyond this number of tasks followed, the expired entries are dropped.
     */
    private const int MAX_TRACKED_TASKS = 100;

    /**
     * @var array<string, \DateTimeImmutable>
     */
    private array $lastProgressAt = [];

    public function __construct(
        private readonly PusherManager $pusherManager,
        private readonly ClockInterface $clock,
    ) {
    }

    public function status(string $taskId, int $status): void
    {
        if (in_array($status, [
            OperationTask::STATUS_COMPLETED,
            OperationTask::STATUS_FAILED,
            OperationTask::STATUS_CANCELLED,
        ], true)) {
            unset($this->lastProgressAt[$taskId]);
        }

        $this->push($taskId, self::EVENT_STATUS, ['status' => $status]);
    }

    public function progress(string $taskId): void
    {
        $now = $this->clock->now();
        $last = $this->lastProgressAt[$taskId] ?? null;
        if (null !== $last && !$this->isExpired($last, $now)) {
            return;
        }

        if (null === $last && count($this->lastProgressAt) >= self::MAX_TRACKED_TASKS) {
            $this->lastProgressAt = array_filter(
                $this->lastProgressAt,
                fn (\DateTimeImmutable $at): bool => !$this->isExpired($at, $now),
            );
        }
        $this->lastProgressAt[$taskId] = $now;

        $this->push($taskId, self::EVENT_PROGRESS, []);
    }

    private function isExpired(\DateTimeImmutable $at, \DateTimeImmutable $now): bool
    {
        return $now >= $at->modify(sprintf('+%d milliseconds', self::PROGRESS_INTERVAL_MS));
    }

    /**
     * Direct and best-effort: a failure is only logged, and the circuit breaker
     * skips the pushes while the server is unreachable.
     *
     * @param array<string, mixed> $payload
     */
    private function push(string $taskId, string $event, array $payload): void
    {
        $this->pusherManager->trigger(RealtimeChannel::operationTask($taskId), $event, $payload, direct: true);
    }
}
