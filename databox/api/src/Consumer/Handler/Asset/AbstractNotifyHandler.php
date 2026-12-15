<?php

namespace App\Consumer\Handler\Asset;

use Alchemy\AuthBundle\Repository\UserRepository;
use Alchemy\NotifierBundle\Manager\NotifierManager;
use Alchemy\NotifierBundle\Manager\SubscriptionManager;
use Alchemy\NotifierBundle\Model\NotifySelectorDto;
use Alchemy\NotifierBundle\Model\TopicDto;
use App\Entity\Core\Asset;
use App\Security\Voter\AbstractVoter;
use App\Service\Asset\Attribute\AssetNameResolver;
use App\Service\Notification\UserPermissionChecker;
use Doctrine\ORM\EntityManagerInterface;

abstract readonly class AbstractNotifyHandler
{
    public function __construct(
        protected AssetNameResolver $assetNameResolver,
        protected NotifierManager $notifierManager,
        protected EntityManagerInterface $em,
        protected UserRepository $userRepository,
        private SubscriptionManager $subscriptionManager,
        private UserPermissionChecker $userPermissionChecker,
    ) {
    }

    protected function getUsername(string $userId): string
    {
        $user = $this->userRepository->getUser($userId);

        return $user ? $user['username'] : 'Deleted User';
    }

    /**
     * The subscribers of $selector who can read $asset, as a selector of users: an attribute filter
     * rule may hide the asset from some of them, who must not get its name. Null when there is none.
     *
     * @param array<string, bool> $readers whether each user can read the asset, shared between the
     *                                     selectors of a notification
     */
    protected function createReadersSelector(NotifySelectorDto $selector, Asset $asset, TopicDto $topic, array &$readers): ?NotifySelectorDto
    {
        $userIds = [];
        foreach ($this->subscriptionManager->getSubscriberUserIds($selector) as $userId) {
            if ($readers[$userId] ??= $this->userPermissionChecker->isGranted($userId, AbstractVoter::READ, $asset)) {
                $userIds[] = $userId;
            }
        }

        return [] === $userIds ? null : new NotifySelectorDto(userIds: $userIds, topic: $topic);
    }
}
