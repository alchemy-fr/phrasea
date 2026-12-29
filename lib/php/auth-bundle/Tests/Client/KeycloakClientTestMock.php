<?php

declare(strict_types=1);

namespace Alchemy\AuthBundle\Tests\Client;

use Alchemy\AuthBundle\Security\JwtValidator;
use Lcobucci\JWT\Configuration;
use Lcobucci\JWT\Signer\Key\InMemory;
use Lcobucci\JWT\Signer\Rsa\Sha256;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

class KeycloakClientTestMock implements HttpClientInterface
{
    final public const string USER_TOKEN = '__VALID_USER_TOKEN__';
    final public const string ADMIN_TOKEN = '__VALID_ADMIN_TOKEN__';

    /**
     * Authorization code of the admin user, exchanged for its tokens.
     */
    final public const string ADMIN_AUTHORIZATION_CODE = '__VALID_ADMIN_CODE__';

    final public const string USER_UID = '12345678-fc1a-492b-9e76-c2e8e6979786';
    final public const string OTHER_USER_UID = '99999999-fc1a-492b-9e76-c2e8e6979786';
    final public const string ADMIN_UID = '42424242-fc1a-492b-9e76-c2e8e6979786';
    /**
     * A user disabled in the IdP: it cannot log in nor be impersonated.
     */
    final public const string DISABLED_USER_UID = '00000000-fc1a-492b-9e76-c2e8e6979786';

    final public const array USERS = [
        self::ADMIN_UID => [
            'username' => 'admin',
            'roles' => ['admin', 'databox', 'expose', 'uploader'],
            'resource_access' => [
                'realm-management' => ['roles' => ['impersonation', 'manage-clients', 'view-clients']],
            ],
        ],
        self::OTHER_USER_UID => [
            'username' => 'other_user',
            'roles' => ['databox', 'expose', 'uploader'],
        ],
        self::USER_UID => [
            'username' => 'user',
            'roles' => ['databox', 'expose', 'uploader'],
        ],
    ];

    final public const string GROUP_UID = '77777777-fc1a-492b-9e76-c2e8e6979786';
    /**
     * Name of GROUP_UID: a top level group of this name already exists.
     */
    final public const string GROUP_NAME = 'group';

    /**
     * Groups created during the test, by ID, as sent to the IdP (renames included).
     *
     * @var array<string, array<string, mixed>>
     */
    public static array $createdGroups = [];

    /**
     * Write requests sent to the groups and memberships of the admin API during the test:
     * method, path, token of the Authorization header and JSON body.
     *
     * @var list<array{method: string, path: string, token: ?string, json: mixed}>
     */
    public static array $groupWrites = [];

    /**
     * Users created during the test, by ID, as sent to the IdP.
     *
     * @var array<string, array<string, mixed>>
     */
    public static array $createdUsers = [];

    public static function resetUsers(): void
    {
        self::$createdUsers = [];
    }

    public static function resetGroups(): void
    {
        self::$createdGroups = [];
        self::$groupWrites = [];
    }

    /**
     * Client ID refused by the IdP on creation, as already taken.
     */
    final public const string EXISTING_CLIENT_ID = 'expose-integration';

    /**
     * OAuth clients of the realm, as returned by the IdP.
     */
    final public const array CLIENTS = [
        [
            'id' => 'c0000001-fc1a-492b-9e76-c2e8e6979786',
            'clientId' => 'expose-integration',
            'name' => 'Expose integration',
            'enabled' => true,
            'publicClient' => true,
            'bearerOnly' => false,
            'standardFlowEnabled' => true,
            'rootUrl' => 'http://localhost',
            'redirectUris' => ['http://localhost/*'],
            'defaultClientScopes' => ['web-origins', 'profile', 'roles', 'expose-api', 'email'],
        ],
        [
            'id' => 'c0000002-fc1a-492b-9e76-c2e8e6979786',
            'clientId' => 'databox-app',
            'name' => 'Databox',
            'enabled' => true,
            'publicClient' => true,
            'bearerOnly' => false,
            'standardFlowEnabled' => true,
            'rootUrl' => 'https://databox.phrasea.test',
            'redirectUris' => ['/*'],
            'defaultClientScopes' => ['web-origins', 'profile', 'roles', 'databox-api', 'email'],
        ],
        [
            'id' => 'c0000003-fc1a-492b-9e76-c2e8e6979786',
            'clientId' => 'databox-admin',
            'enabled' => true,
            'publicClient' => false,
            'bearerOnly' => false,
            'standardFlowEnabled' => true,
            'redirectUris' => ['http://localhost/*'],
        ],
        [
            'id' => 'c0000004-fc1a-492b-9e76-c2e8e6979786',
            'clientId' => 'account-console',
            'name' => '${client_account-console}',
            'enabled' => true,
            'publicClient' => true,
            'bearerOnly' => false,
            'standardFlowEnabled' => true,
            'rootUrl' => '${authBaseUrl}',
            'redirectUris' => ['/realms/phrasea/account/*'],
        ],
        [
            'id' => 'c0000005-fc1a-492b-9e76-c2e8e6979786',
            'clientId' => 'an-integration',
            'enabled' => true,
            'publicClient' => true,
            'bearerOnly' => false,
            'standardFlowEnabled' => true,
            'redirectUris' => ['http://localhost/integrations/11111111-1111-1111-1111-111111111111/code'],
            'attributes' => [
                'phrasea.created_by' => 'databox',
            ],
            'defaultClientScopes' => ['web-origins', 'profile', 'roles', 'expose-api', 'email'],
        ],
    ];

    /**
     * Client scopes of the realm, as returned by the IdP.
     */
    final public const array CLIENT_SCOPES = [
        ['id' => 'd0000001-fc1a-492b-9e76-c2e8e6979786', 'name' => 'profile'],
        ['id' => 'd0000002-fc1a-492b-9e76-c2e8e6979786', 'name' => 'databox-api'],
        ['id' => 'd0000003-fc1a-492b-9e76-c2e8e6979786', 'name' => 'expose-api'],
        ['id' => 'd0000004-fc1a-492b-9e76-c2e8e6979786', 'name' => 'uploader-api'],
    ];

    /**
     * Client scopes added to the default ones of a client during the test: client UUID => scope IDs.
     *
     * @var array<string, list<string>>
     */
    public static array $addedDefaultClientScopes = [];

    /**
     * Clients created during the test, by client ID, as sent to the IdP.
     *
     * @var array<string, array<string, mixed>>
     */
    public static array $createdClients = [];

    /**
     * Members of the groups, as returned by the IdP.
     */
    final public const array GROUP_MEMBERS = [
        self::GROUP_UID => [
            ['id' => self::USER_UID, 'username' => 'user', 'enabled' => true],
            ['id' => self::OTHER_USER_UID, 'username' => 'other_user', 'enabled' => true],
            ['id' => self::DISABLED_USER_UID, 'username' => 'disabled_user', 'enabled' => false],
        ],
    ];

    /**
     * The client of the user tokens ("azp" claim).
     */
    final public const string CLIENT_ID = 'test-app';

    /**
     * The client of the client credentials tokens.
     */
    final public const string MACHINE_CLIENT_ID = 'machine_client';

    /**
     * @param string[]      $extraRoles     realm roles granted on top of the user's ones (e.g. an application role)
     * @param string[]|null $groups         the user's groups, instead of its ones in USERS
     * @param array|null    $resourceAccess the client roles ("resource_access" claim), instead of its ones in USERS
     */
    public static function getJwtFor(string $userId, array $extraRoles = [], ?array $groups = null, ?array $resourceAccess = null): string
    {
        return self::createJwt([
            'preferred_username' => self::USERS[$userId]['username'],
            'roles' => array_values(array_unique([...(self::USERS[$userId]['roles'] ?? []), ...$extraRoles])),
            'groups' => $groups ?? self::USERS[$userId]['groups'] ?? [],
            'resource_access' => $resourceAccess ?? self::USERS[$userId]['resource_access'] ?? [],
        ], $userId);
    }

    public static function getClientCredentialJwt(string $scope = ''): string
    {
        return self::createJwt([
            'azp' => self::MACHINE_CLIENT_ID,
            'client_id' => self::MACHINE_CLIENT_ID,
            'roles' => [],
            'scope' => $scope,
        ]);
    }

    /**
     * The audience of the API under test, given to the forged tokens: the name of its application
     * (alchemy_core.app_name), declared as API_AUDIENCE in its .env.test and read as the kernel reads it.
     */
    public static function getApiAudience(): string
    {
        $audience = $_ENV['API_AUDIENCE'] ?? $_SERVER['API_AUDIENCE'] ?? getenv('API_AUDIENCE');
        if (!is_string($audience) || '' === $audience) {
            throw new \LogicException('API_AUDIENCE is not defined');
        }

        return $audience;
    }

    /**
     * An access token of the realm, as Keycloak issues them (issuer, dates, "typ", "azp" claims, and the
     * API under test as audience), signed with the test key.
     *
     * @param array<string, mixed> $claims the other claims, or ones replacing the defaults ("azp", "typ", "aud"…);
     *                                     null removes a claim
     */
    public static function createJwt(array $claims, ?string $subject = null): string
    {
        $key = InMemory::file(__DIR__.'/key.pem');
        $configuration = Configuration::forAsymmetricSigner(
            new Sha256(),
            $key,
            InMemory::file(__DIR__.'/key.pub'),
        );

        $now = new \DateTimeImmutable();
        $builder = $configuration
            ->builder()
            ->issuedBy(getenv('KEYCLOAK_URL').'/realms/phrasea')
            ->issuedAt($now)
            ->canOnlyBeUsedAfter($now)
            ->expiresAt($now->modify('+1 hour'));
        if (null !== $subject) {
            $builder = $builder->relatedTo($subject);
        }

        foreach ([
            'typ' => JwtValidator::ACCESS_TOKEN_TYPE,
            'azp' => self::CLIENT_ID,
            'aud' => self::getApiAudience(),
            ...$claims,
        ] as $name => $value) {
            if (null === $value) {
                continue;
            }
            $builder = 'aud' === $name
                ? $builder->permittedFor(...(array) $value)
                : $builder->withClaim($name, $value);
        }

        return $builder->getToken(new Sha256(), $key)->toString();
    }

    /**
     * Query of the last request sent to each path, for the tests to check what reached the IdP.
     *
     * @var array<string, array<string, mixed>>
     */
    public static array $lastQueries = [];

    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        $args = [$method, $url, $options];
        self::$lastQueries[(string) parse_url($url, PHP_URL_PATH)] = $options['query'] ?? [];
        if ('POST' === $method && str_ends_with($url, '/token')) {
            if ('client_credentials' === $options['body']['grant_type']) {
                return $this->createResponse($args, 200, [
                    'access_token' => self::ADMIN_TOKEN,
                    'expires_in' => time() + 3600,
                ]);
            }
            if ('authorization_code' === $options['body']['grant_type'] && self::ADMIN_AUTHORIZATION_CODE === $options['body']['code']) {
                return $this->createResponse($args, 200, [
                    'access_token' => self::getJwtFor(self::ADMIN_UID),
                    'refresh_token' => '__REFRESH_TOKEN__',
                    'expires_in' => time() + 3600,
                ]);
            }
            $this->createResponse($args, 401, [
                'error' => 'invalid_grant_type_for_test',
            ]);
        }

        if (str_ends_with($url, '/admin/realms/phrasea/clients')) {
            return $this->handleClients($args);
        }

        if ('GET' === $method && str_ends_with($url, '/admin/realms/phrasea/client-scopes')) {
            return $this->createResponse($args, 200, self::CLIENT_SCOPES);
        }

        if ('PUT' === $method && 1 === preg_match('#/admin/realms/phrasea/clients/([^/]+)/default-client-scopes/([^/]+)$#', $url, $match)) {
            if (null === self::getClientScopeName($match[2])) {
                return $this->createResponse($args, 404, [
                    'error' => 'Could not find client scope',
                ]);
            }
            self::$addedDefaultClientScopes[$match[1]][] = $match[2];

            return $this->createResponse($args, 204, []);
        }

        if ('GET' !== $method && 1 === preg_match('#/admin/realms/phrasea/(?:groups(?:/[^/]+)?|users/[^/]+/groups/[^/]+)$#', $url)) {
            return $this->handleGroupWrite($args);
        }

        if (1 === preg_match('#/admin/realms/phrasea/users/([^/]+)/role-mappings/realm/composite$#', $url, $match)) {
            return $this->createResponse($args, 200, array_map(fn (string $role): array => [
                'name' => $role,
            ], self::USERS[$match[1]]['roles'] ?? []));
        }

        if (1 === preg_match('#/admin/realms/phrasea/users/([^/]+)/groups$#', $url, $match)) {
            return $this->createResponse($args, 200, array_map(fn (string $group): array => [
                'id' => $group,
            ], self::USERS[$match[1]]['groups'] ?? []));
        }

        if (1 === preg_match('#/admin/realms/phrasea/groups/([^/]+)/members$#', $url, $match)) {
            return $this->createResponse($args, 200, array_slice(
                self::GROUP_MEMBERS[$match[1]] ?? [],
                (int) ($options['query']['first'] ?? 0),
                (int) ($options['query']['max'] ?? 100),
            ));
        }

        if (1 === preg_match('#/admin/realms/phrasea/groups/([^/]+)$#', $url, $match)) {
            if (null === $name = self::getGroupName($match[1])) {
                return $this->createResponse($args, 404, [
                    'error' => 'Could not find group by id',
                ]);
            }

            return $this->createResponse($args, 200, [
                'id' => $match[1],
                'name' => $name,
                'path' => '/'.$name,
            ]);
        }

        if (1 === preg_match('#/admin/realms/phrasea/users/([^/]+)$#', $url, $match) && self::DISABLED_USER_UID === $match[1]) {
            return $this->createResponse($args, 200, [
                'id' => $match[1],
                'username' => 'disabled_user',
                'enabled' => false,
            ]);
        }

        if (1 === preg_match('#/admin/realms/phrasea/users/(\d+)$#', $url, $match)) {
            return $this->createResponse($args, 200, array_merge(self::USERS[$match[1]], [
                'id' => $match[1],
            ]));
        }

        $search = (string) ($options['query']['search'] ?? '');
        if ('GET' === $method && str_ends_with($url, '/admin/realms/phrasea/users') && str_starts_with($search, 'id:')) {
            $ids = array_intersect(explode(' ', substr($search, 3)), array_keys(self::USERS));

            return $this->createResponse($args, 200, array_values(array_map(fn (string $id): array => [
                'id' => $id,
                'username' => self::USERS[$id]['username'],
                'firstName' => 'Test',
                'lastName' => 'User',
                'email' => self::USERS[$id]['username'].'@phrasea.test',
                'enabled' => true,
                'attributes' => ['department' => ['Test']],
            ], $ids)));
        }

        if (str_ends_with($url, '/admin/realms/phrasea/users') && 'POST' === $method) {
            $username = (string) ($options['json']['username'] ?? '');
            if ([] !== self::findCreatedUsers($username)) {
                return $this->createResponse($args, 409, ['errorMessage' => 'User exists with same username']);
            }
            $hash = md5('user:'.$username);
            $userId = sprintf('%s-%s-%s-%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 12, 4), substr($hash, 16, 4), substr($hash, 20, 12));
            self::$createdUsers[$userId] = $options['json'];

            return $this->createResponse($args, 201, [], ['Location' => $url.'/'.$userId]);
        }

        $username = $options['query']['username'] ?? null;
        if ('GET' === $method && str_ends_with($url, '/admin/realms/phrasea/users') && is_string($username)) {
            return $this->createResponse($args, 200, self::findCreatedUsers($username));
        }

        if ('GET' === $method && str_ends_with($url, '/admin/realms/phrasea/groups') && '' !== $search && 'true' === ($options['query']['exact'] ?? null)) {
            $groups = [];
            foreach (self::$createdGroups as $groupId => $group) {
                if ($search === ($group['name'] ?? null)) {
                    $groups[] = ['id' => $groupId, 'name' => $search, 'path' => '/'.$search];
                }
            }

            return $this->createResponse($args, 200, $groups);
        }

        return match (true) {
            str_ends_with($url, '/realms/phrasea') => $this->createResponse($args, 200, [
                'public_key' => file_get_contents(__DIR__.'/key.pub'),
            ]),
            str_ends_with($url, '/admin/realms/phrasea/users'),
            str_ends_with($url, '/admin/realms/phrasea/groups') => $this->createResponse($args, 200, []),
            str_contains($url, '/admin/realms/phrasea/users/') => $this->createResponse($args, 200, [
                'id' => '123',
                'username' => 'user',
                'firstName' => 'Test',
                'lastName' => 'User',
                'email' => 'user@phrasea.test',
                'attributes' => ['department' => ['Test']],
            ]),
            default => throw new \InvalidArgumentException(sprintf('Unsupported mock for URI "%s"', $url)),
        };
    }

    private function handleClients(array $args): ResponseInterface
    {
        [$method, , $options] = $args;

        if ('POST' === $method) {
            $data = $options['json'] ?? [];
            $clientId = (string) ($data['clientId'] ?? '');
            if (self::EXISTING_CLIENT_ID === $clientId || isset(self::$createdClients[$clientId])) {
                return $this->createResponse($args, 409, [
                    'errorMessage' => sprintf('Client %s already exists', $clientId),
                ]);
            }
            self::$createdClients[$clientId] = $data;

            return $this->createResponse($args, 201, []);
        }

        $query = $options['query'] ?? [];
        $clients = [...self::CLIENTS];
        foreach (self::$createdClients as $clientId => $data) {
            $clients[] = [
                // The default scopes of the realm, when the representation sent has none
                'defaultClientScopes' => ['web-origins', 'profile', 'roles', 'email'],
                ...$data,
                'id' => md5($clientId),
            ];
        }
        foreach ($clients as $i => $client) {
            foreach (self::$addedDefaultClientScopes[$client['id']] ?? [] as $scopeId) {
                $clients[$i]['defaultClientScopes'] = array_values(array_unique([
                    ...$clients[$i]['defaultClientScopes'] ?? [],
                    self::getClientScopeName($scopeId),
                ]));
            }
        }

        if (isset($query['clientId'])) {
            $search = 'true' === (string) ($query['search'] ?? 'false');
            $clients = array_filter($clients, fn (array $client): bool => $search
                ? false !== stripos($client['clientId'], (string) $query['clientId'])
                : $client['clientId'] === $query['clientId']);
        }

        return $this->createResponse($args, 200, array_slice(
            array_values($clients),
            (int) ($query['first'] ?? 0),
            (int) ($query['max'] ?? 100),
        ));
    }

    private static function getClientScopeName(string $scopeId): ?string
    {
        foreach (self::CLIENT_SCOPES as $scope) {
            if ($scopeId === $scope['id']) {
                return $scope['name'];
            }
        }

        return null;
    }

    /**
     * Name of a group known by the IdP, null for an unknown group.
     */
    private static function getGroupName(string $groupId): ?string
    {
        if (isset(self::$createdGroups[$groupId])) {
            return (string) self::$createdGroups[$groupId]['name'];
        }

        return isset(self::GROUP_MEMBERS[$groupId]) ? self::GROUP_NAME : null;
    }

    private static function isGroupNameTaken(string $name, ?string $exceptId = null): bool
    {
        foreach ([...array_keys(self::GROUP_MEMBERS), ...array_keys(self::$createdGroups)] as $groupId) {
            if ($groupId !== $exceptId && self::getGroupName((string) $groupId) === $name) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function findCreatedUsers(string $username): array
    {
        $users = [];
        foreach (self::$createdUsers as $userId => $user) {
            if ($username === ($user['username'] ?? null)) {
                $users[] = ['id' => $userId, 'username' => $username, 'email' => $user['email'] ?? null, 'enabled' => $user['enabled'] ?? true];
            }
        }

        return $users;
    }

    /**
     * Group creation, rename and deletion, membership changes: what Keycloak answers to an
     * allowed token (204, 201 with the Location of the created group, 404, 409 on a taken name).
     */
    private function handleGroupWrite(array $args): ResponseInterface
    {
        [$method, $url, $options] = $args;
        $path = (string) parse_url($url, PHP_URL_PATH);
        $json = $options['json'] ?? null;
        $authorization = $options['headers']['Authorization'] ?? null;
        self::$groupWrites[] = [
            'method' => $method,
            'path' => $path,
            'token' => is_string($authorization) ? preg_replace('#^Bearer #', '', $authorization) : null,
            'json' => $json,
        ];
        $notFound = fn (): ResponseInterface => $this->createResponse($args, 404, [
            'error' => 'Could not find group by id',
        ]);
        $conflict = fn (string $name): ResponseInterface => $this->createResponse($args, 409, [
            'errorMessage' => sprintf('Top level group named \'%s\' already exists.', $name),
        ]);

        if (1 === preg_match('#/users/[^/]+/groups/([^/]+)$#', $path, $match)) {
            return null !== self::getGroupName($match[1]) ? $this->createResponse($args, 204, []) : $notFound();
        }

        if (str_ends_with($path, '/groups')) {
            $name = (string) ($json['name'] ?? '');
            if (self::isGroupNameTaken($name)) {
                return $conflict($name);
            }
            $hash = md5($name);
            $groupId = sprintf('%s-%s-%s-%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 12, 4), substr($hash, 16, 4), substr($hash, 20, 12));
            self::$createdGroups[$groupId] = $json;

            return $this->createResponse($args, 201, [], [
                'Location' => $url.'/'.$groupId,
            ]);
        }

        preg_match('#/groups/([^/]+)$#', $path, $match);
        $groupId = $match[1];
        if (null === $currentName = self::getGroupName($groupId)) {
            return $notFound();
        }

        if ('DELETE' === $method) {
            unset(self::$createdGroups[$groupId]);

            return $this->createResponse($args, 204, []);
        }

        $name = $json['name'] ?? $currentName;
        if (self::isGroupNameTaken($name, $groupId)) {
            return $conflict($name);
        }
        self::$createdGroups[$groupId] = [
            ...self::$createdGroups[$groupId] ?? [],
            ...$json,
            'name' => $name,
        ];

        return $this->createResponse($args, 204, []);
    }

    private function createResponse(array $args, int $code, array $data, array $headers = []): ResponseInterface
    {
        $callback = function ($method, $url, $options) use ($code, $data, $headers): MockResponse {
            return new JsonMockResponse($data, [
                'http_code' => $code,
                'response_headers' => $headers,
            ]);
        };

        $client = new MockHttpClient($callback);

        return $client->request(...$args);
    }

    public function stream(iterable|ResponseInterface $responses, ?float $timeout = null): ResponseStreamInterface
    {
        throw new \LogicException('Not implemented yet');
    }

    public function withOptions(array $options): static
    {
        return $this;
    }
}
