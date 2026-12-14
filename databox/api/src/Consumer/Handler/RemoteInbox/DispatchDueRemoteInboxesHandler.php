<?php

declare(strict_types=1);

namespace App\Consumer\Handler\RemoteInbox;

use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Core\RemoteInbox\RemoteInboxIntegration;
use App\Integration\Core\RemoteInbox\RemoteInboxPoller;
use App\Integration\IntegrationManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Queues the poll of every enabled remote inbox whose poll interval is over, unless one is
 * already waiting in the queue (the last poll date only changes once it is handled).
 */
#[AsMessageHandler]
final readonly class DispatchDueRemoteInboxesHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private IntegrationManager $integrationManager,
        private RemoteInboxPoller $poller,
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(DispatchDueRemoteInboxes $message): void
    {
        $now = new \DateTimeImmutable();

        $integrations = $this->em->getRepository(WorkspaceIntegration::class)->findBy([
            'integration' => RemoteInboxIntegration::NAME,
            'enabled' => true,
        ]);

        foreach ($integrations as $integration) {
            try {
                $interval = max(1, (int) ($this->integrationManager->getIntegrationConfiguration($integration)['pollInterval'] ?? 5));
            } catch (\Throwable $e) {
                $this->logger->warning(sprintf('Remote inbox "%s": invalid configuration: %s', $integration->getId(), $e->getMessage()), [
                    'exception' => $e,
                ]);

                continue;
            }

            $lastPolledAt = $this->poller->getLastPolledAt($integration);
            // A few seconds of margin: the schedule runs every minute
            if (null !== $lastPolledAt && $lastPolledAt->getTimestamp() + $interval * 60 - 10 > $now->getTimestamp()) {
                continue;
            }

            if ($this->poller->isPollQueued($integration, $now)) {
                continue;
            }

            $this->poller->markPollQueued($integration, $now);
            $this->bus->dispatch(new PollRemoteInbox($integration->getId()));
        }
    }
}
