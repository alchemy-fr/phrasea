<?php

declare(strict_types=1);

namespace App\Tests\Unit\Listener;

use App\Consumer\Handler\AssetConsumerNotify;
use App\Consumer\Handler\CommitAcknowledge;
use App\Consumer\TargetDeliveryException;
use App\Consumer\TargetDeliveryReporter;
use App\Listener\TargetDeliveryRetryExhaustedListener;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\HandlerFailedException;

class TargetDeliveryRetryExhaustedListenerTest extends TestCase
{
    public function testTheOwnerIsToldOnceTheWorkerGivesUp(): void
    {
        $reporter = $this->createMock(TargetDeliveryReporter::class);
        $reporter->expects($this->once())
            ->method('reportRetriesExhausted')
            ->with('commit-id', 503);

        new TargetDeliveryRetryExhaustedListener($reporter)(self::createEvent(
            new AssetConsumerNotify('commit-id'),
            new TargetDeliveryException('Target could not be notified', 503),
        ));
    }

    public function testATargetThatDidNotAnswerHasNoStatus(): void
    {
        $reporter = $this->createMock(TargetDeliveryReporter::class);
        $reporter->expects($this->once())
            ->method('reportRetriesExhausted')
            ->with('commit-id', null);

        new TargetDeliveryRetryExhaustedListener($reporter)(self::createEvent(
            new AssetConsumerNotify('commit-id'),
            new TargetDeliveryException('Target could not be notified'),
        ));
    }

    public function testNothingIsReportedWhileTheWorkerRetries(): void
    {
        $reporter = $this->createMock(TargetDeliveryReporter::class);
        $reporter->expects($this->never())->method('reportRetriesExhausted');

        $event = self::createEvent(new AssetConsumerNotify('commit-id'), new TargetDeliveryException('Target could not be notified', 503));
        $event->setForRetry();

        new TargetDeliveryRetryExhaustedListener($reporter)($event);
    }

    public function testAnErrorThatIsNotOfTheTargetIsNotReported(): void
    {
        $reporter = $this->createMock(TargetDeliveryReporter::class);
        $reporter->expects($this->never())->method('reportRetriesExhausted');

        new TargetDeliveryRetryExhaustedListener($reporter)(self::createEvent(
            new AssetConsumerNotify('commit-id'),
            new \RuntimeException('There is no asset'),
        ));
    }

    public function testAnotherMessageIsNotReported(): void
    {
        $reporter = $this->createMock(TargetDeliveryReporter::class);
        $reporter->expects($this->never())->method('reportRetriesExhausted');

        new TargetDeliveryRetryExhaustedListener($reporter)(self::createEvent(
            new CommitAcknowledge('commit-id'),
            new TargetDeliveryException('Target could not be notified', 503),
        ));
    }

    private static function createEvent(object $message, \Throwable $error): WorkerMessageFailedEvent
    {
        $envelope = new Envelope($message);

        return new WorkerMessageFailedEvent($envelope, 'p2', new HandlerFailedException($envelope, [$error]));
    }
}
