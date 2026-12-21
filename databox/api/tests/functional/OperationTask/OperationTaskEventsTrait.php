<?php

declare(strict_types=1);

namespace App\Tests\Functional\OperationTask;

use Alchemy\CoreBundle\Pusher\PusherManager;
use App\OperationTask\OperationTaskPusher;
use App\Realtime\RealtimeChannel;
use PHPUnit\Framework\TestCase;
use Pusher\Pusher;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Realtime is disabled in the test environment: an OperationTaskPusher on a simulated
 * Pusher client records the events sent instead. Its clock never moves, so that only
 * the first progress event of a task goes through.
 *
 * @phpstan-require-extends TestCase
 */
trait OperationTaskEventsTrait
{
    /**
     * @var list<array{string, string, array<string, mixed>}>
     */
    private array $taskEvents = [];

    private function createTaskPusher(): OperationTaskPusher
    {
        $pusher = $this->createMock(Pusher::class);
        $pusher->method('getSettings')->willReturn(['host' => 'sockudo']);
        $pusher->method('trigger')->willReturnCallback(function (string $channel, string $event, array $data): object {
            $this->taskEvents[] = [$channel, $event, $data];

            return new \stdClass();
        });

        return new OperationTaskPusher(
            new PusherManager($pusher, $this->createMock(MessageBusInterface::class)),
            new MockClock(),
        );
    }

    /**
     * @return list<array{string, array<string, mixed>}> the event names and payloads sent on the channel of the task
     */
    private function getTaskEvents(string $taskId): array
    {
        $channel = RealtimeChannel::operationTask($taskId);

        return array_values(array_map(
            static fn (array $e): array => [$e[1], $e[2]],
            array_filter($this->taskEvents, static fn (array $e): bool => $e[0] === $channel),
        ));
    }
}
