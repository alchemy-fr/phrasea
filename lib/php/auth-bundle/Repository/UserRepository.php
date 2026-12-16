<?php

declare(strict_types=1);

namespace Alchemy\AuthBundle\Repository;

use Alchemy\AclBundle\Model\AclUserInterface;
use Alchemy\AuthBundle\Security\JwtUser;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Contracts\Service\ResetInterface;

class UserRepository extends AbstractKeycloakRepository implements UserRepositoryInterface, ResetInterface
{
    /**
     * As long as the shared cache keeps a user.
     */
    private const int LOCAL_LIFETIME = 60;

    private const int LOCAL_MAX_USERS = 1000;

    /**
     * The users already read by this process: the shared cache costs a round trip per
     * read, and a list of objects asks for the same few owners once per object.
     * Emptied between two requests or messages.
     */
    private ?ArrayAdapter $localUsers = null;

    public function getUsers(array $options = []): array
    {
        $accessToken = $options['access_token'] ?? null;
        unset($options['access_token']);
        if (null !== $accessToken) {
            return $this->oauthClient->getUsers($accessToken, $options);
        }

        return $this->keycloakRealmCache->get('users_'.md5(json_encode($options, JSON_THROW_ON_ERROR)), function () use ($options): array {
            return $this->executeWithAccessToken(fn (string $accessToken): array => $this->oauthClient->getUsers($accessToken, $options));
        });
    }

    public function getUsersByIds(array $ids, array $options = []): array
    {
        $accessToken = $options['access_token'] ?? null;
        unset($options['access_token']);
        if (null !== $accessToken) {
            return $this->oauthClient->getUsersByIds($accessToken, $ids, $options);
        }

        $ids = array_values(array_unique($ids));
        sort($ids);

        $users = $this->keycloakRealmCache->get('ubid_'.count($ids).'_'.md5(implode(',', $ids)), function () use (
            $ids,
            $options
        ): array {
            return $this->executeWithAccessToken(fn (string $accessToken,
            ): array => $this->oauthClient->getUsersByIds($accessToken, $ids, $options));
        });

        foreach ($users as $userId => $user) {
            foreach ([$this->keycloakRealmCache, $this->getLocalUsers()] as $cache) {
                if ($cache instanceof CacheItemPoolInterface) {
                    $item = $cache->getItem('u_'.$userId);
                    $item->set($user);
                    $cache->save($item);
                }
            }
        }

        return $users;
    }

    public function getUser(string $userId, array $options = []): ?array
    {
        if (isset($options['access_token'])) {
            return $this->oauthClient->getUser($options['access_token'], $userId, $options);
        }

        return $this->getLocalUsers()->get('u_'.$userId, fn (): ?array => $this->keycloakRealmCache->get('u_'.$userId, function () use ($userId): ?array {
            return $this->executeWithAccessToken(fn (string $accessToken): ?array => $this->oauthClient->getUser($accessToken, $userId));
        }));
    }

    public function reset(): void
    {
        $this->localUsers?->reset();
    }

    /**
     * Not cached: used to impersonate the user, whose permissions must be
     * exactly the current ones.
     *
     * @return string[] effective realm role names
     */
    public function getUserRoles(string $userId): array
    {
        $roles = $this->executeWithAccessToken(fn (string $accessToken): array => $this->oauthClient->getUserEffectiveRealmRoles($accessToken, $userId));

        return array_values(array_map(fn (array $role): string => $role['name'], $roles));
    }

    /**
     * Not cached: used to impersonate the user, whose permissions must be
     * exactly the current ones.
     *
     * @return string[]
     */
    public function getUserGroupIds(string $userId): array
    {
        $groups = $this->executeWithAccessToken(fn (string $accessToken): array => $this->oauthClient->getUserGroups($accessToken, $userId));

        return array_values(array_map(fn (array $group): string => $group['id'], $groups));
    }

    /**
     * @param JwtUser $user
     */
    public function getAclGroupsId(AclUserInterface $user): array
    {
        return $user->getGroups();
    }

    private function getLocalUsers(): ArrayAdapter
    {
        return $this->localUsers ??= new ArrayAdapter(self::LOCAL_LIFETIME, false, 0, self::LOCAL_MAX_USERS);
    }
}
