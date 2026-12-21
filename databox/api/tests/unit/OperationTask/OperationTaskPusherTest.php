<?php

declare(strict_types=1);

namespace App\Tests\Unit\OperationTask;

use Alchemy\CoreBundle\Pusher\PusherManager;
use App\Entity\Admin\OperationTask;
use App\OperationTask\OperationTaskPusher;
use PHPUnit\Framework\TestCase;
use Pusher\Pusher;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Messenger\MessageBusInterface;

class OperationTaskPusherTest extends TestCase
{
    private const string TASK = '4a1c3b6e-2f0d-4c55-9d7c-3b8e8a0b9f10';
    private const string OTHER_TASK = '0b6f2c1e-8d3a-4f7b-9e21-5c4d3b2a1f00';

    private MockClock $clock;

    /**
     * @var list<array{string, string, array<string, mixed>}>
     */
    private array $events = [];

    private OperationTaskPusher $taskPusher;

    protected function setUp(): void
    {
        $pusher = $this->createMock(Pusher::class);
        $pusher->method('getSettings')->willReturn(['host' => 'sockudo']);
        $pusher->method('trigger')->willReturnCallback(function (string $channel, string $event, array $data): object {
            $this->events[] = [$channel, $event, $data];

            return new \stdClass();
        });

        $this->clock = new MockClock('2026-12-01 10:00:00');
        $this->taskPusher = new OperationTaskPusher(
            new PusherManager($pusher, $this->createMock(MessageBusInterface::class)),
            $this->clock,
        );
    }

    public function testSendsOneProgressPerSecondAndPerTask(): void
    {
        $this->taskPusher->progress(self::TASK);
        $this->clock->sleep(0.5);
        $this->taskPusher->progress(self::TASK);
        $this->taskPusher->progress(self::TASK);
        $this->clock->sleep(0.5);
        $this->taskPusher->progress(self::TASK);
        $this->clock->sleep(0.2);
        $this->taskPusher->progress(self::TASK);

        $this->assertSame([
            ['private-task-'.self::TASK, 'progress', []],
            ['private-task-'.self::TASK, 'progress', []],
        ], $this->events);
    }

    public function testTasksAreLimitedIndependently(): void
    {
        $this->taskPusher->progress(self::TASK);
        $this->taskPusher->progress(self::OTHER_TASK);
        $this->taskPusher->progress(self::TASK);
        $this->taskPusher->progress(self::OTHER_TASK);

        $this->assertSame([
            ['private-task-'.self::TASK, 'progress', []],
            ['private-task-'.self::OTHER_TASK, 'progress', []],
        ], $this->events);
    }

    public function testTheStatusIsNeverLimited(): void
    {
        $this->taskPusher->progress(self::TASK);
        $this->taskPusher->status(self::TASK, OperationTask::STATUS_IN_PROGRESS);
        $this->taskPusher->status(self::TASK, OperationTask::STATUS_COMPLETED);

        $this->assertSame([
            ['private-task-'.self::TASK, 'progress', []],
            ['private-task-'.self::TASK, 'status', ['status' => OperationTask::STATUS_IN_PROGRESS]],
            ['private-task-'.self::TASK, 'status', ['status' => OperationTask::STATUS_COMPLETED]],
        ], $this->events);
    }

    public function testATerminatedTaskIsForgotten(): void
    {
        $this->taskPusher->progress(self::TASK);
        $this->taskPusher->status(self::TASK, OperationTask::STATUS_CANCELLED);
        $this->taskPusher->progress(self::TASK);

        $this->assertSame([
            ['private-task-'.self::TASK, 'progress', []],
            ['private-task-'.self::TASK, 'status', ['status' => OperationTask::STATUS_CANCELLED]],
            ['private-task-'.self::TASK, 'progress', []],
        ], $this->events);
    }

    public function testExpiredTasksAreDroppedOnceManyAreFollowed(): void
    {
        for ($i = 0; $i < 150; ++$i) {
            $this->taskPusher->progress(sprintf('task-%d', $i));
            $this->clock->sleep(0.1);
        }
        $this->taskPusher->progress('task-149');

        $this->assertCount(150, $this->events);
        $tracked = new \ReflectionProperty(OperationTaskPusher::class, 'lastProgressAt')->getValue($this->taskPusher);
        $this->assertLessThanOrEqual(100, count($tracked));
        $this->assertArrayHasKey('task-149', $tracked);
    }
}
