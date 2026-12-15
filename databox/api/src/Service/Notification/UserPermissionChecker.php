<?php

declare(strict_types=1);

namespace App\Service\Notification;

use Alchemy\AuthBundle\Repository\UserRepository;
use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\AuthBundle\Security\RoleMapper;
use Alchemy\CoreBundle\Cache\TemporaryCacheFactory;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;

/**
 * The permissions of a user other than the current one (e.g. the recipient of a notification),
 * whose roles and groups are read from the identity provider.
 */
readonly class UserPermissionChecker
{
    public function __construct(
        private UserRepository $userRepository,
        private Security $security,
        private RoleMapper $roleMapper,
        private LoggerInterface $logger,
        private TemporaryCacheFactory $temporaryCacheFactory,
    ) {
    }

    public function isGranted(string $userId, string $attribute, object $subject): bool
    {
        try {
            $user = new JwtUser(
                '',
                $userId,
                $userId,
                $this->roleMapper->getRoles($this->userRepository->getUserRoles($userId)),
                $this->userRepository->getUserGroupIds($userId),
            );
        } catch (ClientExceptionInterface) {
            // A user unknown to the identity provider
            return false;
        } catch (HttpClientExceptionInterface $e) {
            // The identity provider is unavailable: this user misses the notification, not the others
            $this->logger->warning(sprintf('Unable to read the permissions of user "%s" for a notification: %s', $userId, $e->getMessage()), [
                'exception' => $e,
            ]);

            return false;
        }

        // The voters cache their decisions by the object id of the token: the token of a previous
        // user, freed, may lend its id to the token of this one.
        $this->temporaryCacheFactory->reset();

        return $this->security->isGrantedForUser($user, $attribute, $subject);
    }
}
