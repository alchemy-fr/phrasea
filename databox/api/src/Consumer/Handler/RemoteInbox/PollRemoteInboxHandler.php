<?php

declare(strict_types=1);

namespace App\Consumer\Handler\RemoteInbox;

use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Core\RemoteInbox\RemoteInboxIntegration;
use App\Integration\Core\RemoteInbox\RemoteInboxPoller;
use App\Integration\Core\RemoteInbox\RemoteInboxUnavailableException;
use App\Integration\IntegrationManager;
use App\Notification\EntityDisableNotifyableException;
use App\Notification\ExceptionNotifier;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Polls a remote inbox. A server which cannot be reached is notified to the owner of the
 * integration, which is disabled after too many such errors (see ExceptionNotifier).
 */
#[AsMessageHandler]
final readonly class PollRemoteInboxHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private IntegrationManager $integrationManager,
        private RemoteInboxPoller $poller,
        private ExceptionNotifier $exceptionNotifier,
    ) {
    }

    public function __invoke(PollRemoteInbox $message): void
    {
        $integration = $this->em->find(WorkspaceIntegration::class, $message->integrationId);
        if (!$integration instanceof WorkspaceIntegration || RemoteInboxIntegration::NAME !== $integration->getIntegration()) {
            return;
        }

        $this->poller->clearPollQueued($integration);
        if (!$integration->isEnabled()) {
            return;
        }

        try {
            $this->poller->run($this->integrationManager->getIntegrationConfiguration($integration), $message->retryFailed);
        } catch (RemoteInboxUnavailableException $e) {
            $this->exceptionNotifier->notifyException(new EntityDisableNotifyableException(
                $integration,
                sprintf('Integration "%s" error', $integration->getName() ?? $integration->getIntegration()),
                $e->getMessage(),
                previous: $e,
            ));
        }
    }
}
