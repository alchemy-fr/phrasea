<?php

namespace Alchemy\MessengerBundle\Middleware;

use Alchemy\MessengerBundle\Message\ReceivedTransportSupportInterface;
use Alchemy\MessengerBundle\Message\RetryCountSupportInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Middleware\MiddlewareInterface;
use Symfony\Component\Messenger\Middleware\StackInterface;
use Symfony\Component\Messenger\Stamp\ConsumedByWorkerStamp;
use Symfony\Component\Messenger\Stamp\HandlerArgumentsStamp;
use Symfony\Component\Messenger\Stamp\ReceivedStamp;
use Symfony\Component\Messenger\Stamp\RedeliveryStamp;

/**
 * Passes the arguments the handlers of a message ask for: they are named arguments,
 * so a handler only receives the ones its message declares to support.
 */
class RetryCountMiddleware implements MiddlewareInterface
{
    public const string SYNC_TRANSPORT = 'sync';

    public function handle(Envelope $envelope, StackInterface $stack): Envelope
    {
        $message = $envelope->getMessage();
        $arguments = [];

        if ($message instanceof RetryCountSupportInterface) {
            $arguments['retryCount'] = RedeliveryStamp::getRetryCountFromEnvelope($envelope);
        }

        if ($message instanceof ReceivedTransportSupportInterface) {
            $arguments['transportName'] = self::getReceivedTransportName($envelope);
        }

        if (!empty($arguments)) {
            $envelope = $envelope->with(new HandlerArgumentsStamp($arguments));
        }

        return $stack->next()->handle($envelope, $stack);
    }

    private static function getReceivedTransportName(Envelope $envelope): ?string
    {
        $stamp = $envelope->last(ReceivedStamp::class);
        if (null === $stamp) {
            return null;
        }

        // The sync transport names its ReceivedStamp after the transport the message was routed to:
        // only a message consumed by a worker can be redelivered.
        if (null === $envelope->last(ConsumedByWorkerStamp::class)) {
            return self::SYNC_TRANSPORT;
        }

        return $stamp->getTransportName();
    }
}
