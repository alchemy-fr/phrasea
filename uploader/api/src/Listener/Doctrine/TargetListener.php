<?php

declare(strict_types=1);

namespace App\Listener\Doctrine;

use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\MessengerBundle\Listener\PostFlushStack;
use App\Consumer\Handler\ResendPendingCommits;
use App\Entity\Target;
use Doctrine\Bundle\DoctrineBundle\Attribute\AsEntityListener;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Doctrine\ORM\Event\PrePersistEventArgs;
use Doctrine\ORM\Events;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Gives a new target its creator as owner, and sends the commits a target was not notified of once it may accept
 * them: when it is enabled again, or when its URL or its authorization changed.
 */
#[AsEntityListener(event: Events::prePersist, method: 'prePersist', entity: Target::class)]
#[AsEntityListener(event: Events::postUpdate, method: 'postUpdate', entity: Target::class)]
final readonly class TargetListener
{
    /**
     * What the answer of the target URL depends on.
     */
    private const array DELIVERY_FIELDS = ['targetUrl', 'authorizationKey', 'authorizationScheme'];

    public function __construct(
        private Security $security,
        private PostFlushStack $postFlushStack,
    ) {
    }

    public function prePersist(Target $target, PrePersistEventArgs $args): void
    {
        if (null !== $target->getOwnerId()) {
            return;
        }

        $user = $this->security->getUser();
        if ($user instanceof JwtUser) {
            $target->setOwnerId($user->getId());
        }
    }

    public function postUpdate(Target $target, PostUpdateEventArgs $args): void
    {
        if (!$target->isEnabled() || empty($target->getTargetUrl())) {
            return;
        }

        $changeSet = $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($target);
        $enabledAgain = isset($changeSet['enabled']) && !$changeSet['enabled'][0];
        if (!$enabledAgain && [] === array_intersect(self::DELIVERY_FIELDS, array_keys($changeSet))) {
            return;
        }

        $this->postFlushStack->addBusMessage(new ResendPendingCommits($target->getId()));
    }
}
