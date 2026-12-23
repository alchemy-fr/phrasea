<?php

declare(strict_types=1);

namespace App\PerfDataset;

use Alchemy\AuthBundle\Client\KeycloakClient;
use Alchemy\AuthBundle\Client\ServiceAccountClient;
use Alchemy\AuthBundle\Exception\GroupAlreadyExistsException;

/**
 * Creates the users and groups of a dataset in Keycloak, with the service account of the application.
 *
 * Running it again reuses the users and groups already there: they are found by name.
 */
final readonly class KeycloakProvisioner
{
    public function __construct(
        private KeycloakClient $keycloakClient,
        private ServiceAccountClient $serviceAccountClient,
    ) {
    }

    /**
     * @param callable(): void|null $onProgress called after each user and group
     *
     * @return array{users: list<array{id: string, username: string}>, groups: list<array{id: string, name: string}>}
     */
    public function provision(int $userCount, int $groupCount, string $prefix, ?string $password, ?callable $onProgress = null): array
    {
        $groups = [];
        foreach (self::groupNames($groupCount, $prefix) as $name) {
            $groups[] = ['id' => $this->getOrCreateGroup($name), 'name' => $name];
            null !== $onProgress && $onProgress();
        }

        $users = [];
        foreach (self::usernames($userCount, $prefix) as $index => $username) {
            $data = self::userRepresentation($username, $prefix);
            if (null !== $password) {
                $data['credentials'] = [['type' => 'password', 'value' => $password, 'temporary' => false]];
            }
            $user = $this->serviceAccountClient->executeWithAccessToken(fn (string $token): array => $this->keycloakClient->createUser($data, $token));
            $userId = (string) $user['id'];
            foreach (DatasetConfig::groupIndexesOfUser($index, $groupCount) as $groupIndex) {
                $this->serviceAccountClient->executeWithAccessToken(function (string $token) use ($userId, $groups, $groupIndex): void {
                    $this->keycloakClient->addUserToGroup($userId, $groups[$groupIndex]['id'], $token);
                });
            }
            $users[] = ['id' => $userId, 'username' => $username];
            null !== $onProgress && $onProgress();
        }

        return ['users' => $users, 'groups' => $groups];
    }

    /**
     * @return array{username: string, email: string, firstName: string, lastName: string, emailVerified: bool, enabled: bool}
     */
    public static function userRepresentation(string $username, string $prefix): array
    {
        return [
            'username' => $username,
            'email' => $username.'@phrasea.local',
            'firstName' => 'Perf',
            'lastName' => ucfirst(substr($username, strlen($prefix))),
            'emailVerified' => true,
            'enabled' => true,
        ];
    }

    /**
     * The prefix the users were created with: the first one is always "<prefix>owner".
     *
     * @param list<array{id: string, username: string}> $users
     */
    public static function prefixOf(array $users): string
    {
        return substr($users[0]['username'], 0, -strlen('owner'));
    }

    /**
     * Users and groups that exist nowhere, for a dataset generated without Keycloak.
     *
     * @return array{users: list<array{id: string, username: string}>, groups: list<array{id: string, name: string}>}
     */
    public static function synthetic(int $userCount, int $groupCount, string $prefix, int $seed): array
    {
        $users = [];
        foreach (self::usernames($userCount, $prefix) as $index => $username) {
            $users[] = ['id' => sprintf('aaaa%04x-0000-4000-8000-%012x', $seed & 0xFFFF, $index), 'username' => $username];
        }
        $groups = [];
        foreach (self::groupNames($groupCount, $prefix) as $index => $name) {
            $groups[] = ['id' => sprintf('bbbb%04x-0000-4000-8000-%012x', $seed & 0xFFFF, $index), 'name' => $name];
        }

        return ['users' => $users, 'groups' => $groups];
    }

    /**
     * @return list<string>
     */
    public static function usernames(int $count, string $prefix): array
    {
        $names = [$prefix.'owner'];
        for ($i = 1; $i < $count; ++$i) {
            $names[] = sprintf('%suser-%03d', $prefix, $i);
        }

        return $names;
    }

    /**
     * @return list<string>
     */
    public static function groupNames(int $count, string $prefix): array
    {
        $names = [];
        for ($i = 0; $i < $count; ++$i) {
            $names[] = $prefix.(Skeleton::GROUP_ROLES[$i] ?? 'team-'.($i + 1 - count(Skeleton::GROUP_ROLES)));
        }

        return $names;
    }

    private function getOrCreateGroup(string $name): string
    {
        return $this->serviceAccountClient->executeWithAccessToken(function (string $token) use ($name): string {
            try {
                return (string) $this->keycloakClient->createGroup(['name' => $name], $token)['id'];
            } catch (GroupAlreadyExistsException) {
                foreach ($this->keycloakClient->getGroups($token, ['query' => ['search' => $name, 'exact' => 'true', 'max' => 10]]) as $group) {
                    if ($name === ($group['name'] ?? null)) {
                        return (string) $group['id'];
                    }
                }

                throw new \RuntimeException(sprintf('Group "%s" exists but cannot be found: check the "view-users" role of the service account', $name));
            }
        });
    }
}
