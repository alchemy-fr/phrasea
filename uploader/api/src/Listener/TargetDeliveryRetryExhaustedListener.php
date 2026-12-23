<?php

declare(strict_types=1);

namespace App\Listener;

use App\Consumer\Handler\AssetConsumerNotify;
use App\Consumer\TargetDeliveryException;
use App\Consumer\TargetDeliveryReporter;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;
use Symfony\Component\Messenger\Exception\WrappedExceptionsInterface;

/**
 * Tells the owner of a target once Messenger gives up sending it a commit.
 *
 * Runs after the listener of Messenger that decides whether the message is retried (priority 100).
 */
#[AsEventListener(event: WorkerMessageFailedEvent::class, priority: 10)]
final readonly class TargetDeliveryRetryExhaustedListener
{
    public function __construct(
        private TargetDeliveryReporter $deliveryReporter,
    ) {
    }

    public function __invoke(WorkerMessageFailedEvent $event): void
    {
        if ($event->willRetry()) {
            return;
        }

        $message = $event->getEnvelope()->getMessage();
        if (!$message instanceof AssetConsumerNotify) {
            return;
        }

        $error = self::findDeliveryException($event->getThrowable());
        if (null === $error) {
            // Not an error of the target
            return;
        }

        $this->deliveryReporter->reportRetriesExhausted($message->getId(), $error->statusCode);
    }

    private static function findDeliveryException(\Throwable $throwable): ?TargetDeliveryException
    {
        if ($throwable instanceof TargetDeliveryException) {
            return $throwable;
        }

        if ($throwable instanceof WrappedExceptionsInterface) {
            foreach ($throwable->getWrappedExceptions(TargetDeliveryException::class, true) as $wrapped) {
                return $wrapped;
            }
        }

        return null;
    }
}
