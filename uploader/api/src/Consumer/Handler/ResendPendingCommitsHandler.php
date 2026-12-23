<?php

declare(strict_types=1);

namespace App\Consumer\Handler;

use App\Consumer\CommitNotifier;
use App\Entity\Commit;
use App\Entity\CommitRepository;
use App\Entity\Target;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Each commit is claimed by CommitNotifier::notifyOnce(), so that two of these messages do not send it twice. A
 * target that still refuses the commits is disabled again, and the remaining ones wait.
 */
#[AsMessageHandler]
final readonly class ResendPendingCommitsHandler
{
    public function __construct(
        private CommitNotifier $commitNotifier,
        private EntityManagerInterface $em,
    ) {
    }

    public function __invoke(ResendPendingCommits $message): void
    {
        $target = $this->em->find(Target::class, $message->getTargetId());
        if (!$target instanceof Target || !$target->isEnabled() || empty($target->getTargetUrl())) {
            return;
        }

        /** @var CommitRepository $repository */
        $repository = $this->em->getRepository(Commit::class);
        foreach ($repository->getPendingNotificationIds($target->getId()) as $commitId) {
            $this->commitNotifier->notifyOnce($commitId);
        }
    }
}
