<?php

declare(strict_types=1);

namespace Alchemy\Workflow\Tests\State;

use Alchemy\Workflow\Date\MicroDateTime;
use Alchemy\Workflow\Event\WorkflowEvent;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\Repository\MemoryStateRepository;
use Alchemy\Workflow\State\WorkflowState;
use PHPUnit\Framework\TestCase;

class SerializationStateTest extends TestCase
{
    public function testWorkflowStateSerialization(): void
    {
        $stateRepository = new MemoryStateRepository();
        $state = new WorkflowState($stateRepository, 'foo', new WorkflowEvent('event', [
            'foo' => 'bar',
            'int' => 1,
        ]), '42');

        $unserialized = unserialize(serialize($state));
        $this->assertInstanceOf(WorkflowState::class, $unserialized);

        $this->assertEquals('42', $unserialized->getId());
        $this->assertEquals($state->getStartedAt(), $unserialized->getStartedAt());
        $this->assertInstanceOf(MicroDateTime::class, $unserialized->getStartedAt());
        $this->assertEquals($state->getEvent()->getName(), 'event');
        $this->assertEquals($state->getEvent()->getInputs()->getArrayCopy(), [
            'foo' => 'bar',
            'int' => 1,
        ]);
        $this->assertNull($unserialized->getEndedAt());

        $state->setEndedAt(new MicroDateTime());

        $unserialized = unserialize(serialize($state));
        $this->assertInstanceOf(WorkflowState::class, $unserialized);
        $this->assertEquals($state->getStartedAt(), $unserialized->getStartedAt());
        $this->assertInstanceOf(MicroDateTime::class, $unserialized->getStartedAt());
        $this->assertInstanceOf(MicroDateTime::class, $unserialized->getEndedAt());
        $this->assertEquals($state->getEndedAt(), $unserialized->getEndedAt());
    }

    public function testJobStateSerializationKeepsTheAttempts(): void
    {
        $state = new JobState('42', 'job', JobState::STATUS_RETRYING, 'state-1', 1);
        $state->setAttempt(3);
        $state->setRetryable(true);
        $state->setRetriedBy('state-2');
        $state->setRetained(true);

        $unserialized = unserialize(serialize($state));

        $this->assertSame(JobState::STATUS_RETRYING, $unserialized->getStatus());
        $this->assertSame(3, $unserialized->getAttempt());
        $this->assertTrue($unserialized->isRetryable());
        $this->assertSame('state-2', $unserialized->getRetriedBy());
        $this->assertTrue($unserialized->isRetained());
    }

    public function testJobStateSerializedBeforeTheAttemptsHasDefaults(): void
    {
        $data = new JobState('42', 'job', JobState::STATUS_FAILURE, 'state-1')->__serialize();
        unset($data['attempt'], $data['retryable'], $data['retriedBy'], $data['retained']);
        $serialized = sprintf('O:%d:"%s":%s', strlen(JobState::class), JobState::class, substr(serialize($data), 2));

        $unserialized = unserialize($serialized);

        $this->assertSame(1, $unserialized->getAttempt());
        $this->assertNull($unserialized->isRetryable());
        $this->assertNull($unserialized->getRetriedBy());
        $this->assertFalse($unserialized->isRetained());
    }
}
