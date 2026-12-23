<?php

declare(strict_types=1);

namespace App\Configurator\Vendor\Keycloak;

use App\Configurator\ConfiguratorInterface;
use App\Configurator\ConfigureContext;
use App\Service\ServiceWaiter;
use App\Util\EnvHelper;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(priority: -100)]
final readonly class KeycloakConfigurator implements ConfiguratorInterface
{
    public function __construct(
        private KeycloakManager $keycloakManager,
        private array $symfonyApplications,
        private array $frontendApplications,
        private ServiceWaiter $serviceWaiter,
    ) {
    }

    public static function getName(): string
    {
        return 'keycloak';
    }

    public function configure(OutputInterface $output, ConfigureContext $context): void
    {
        $keycloakUrl = EnvHelper::getEnv('KEYCLOAK_INTERNAL_URL') ?: EnvHelper::getEnvOrThrow('KEYCLOAK_URL');

        $this->serviceWaiter->waitForService($output, $keycloakUrl.'/realms/master', successCodes: [200]);

        $hasTestPreset = $context->hasPreset('test');
        $hasDevPreset = $context->hasPreset('dev');

        $this->configureRealm();
        $this->configureDefaultClientScopes();

        $adminSubRoles = [
            KeycloakInterface::ROLE_USER_ADMIN => [
                'description' => 'Manage Users',
                'roles' => [],
            ],
            KeycloakInterface::ROLE_GROUP_ADMIN => [
                'description' => 'Manage Groups',
                'roles' => [],
            ],
        ];
        $defaultRoles = [];
        foreach ($this->symfonyApplications as $app) {
            $defaultRoles[$app] = [
                'description' => sprintf('Access to %s app', ucwords($app)),
            ];

            $adminSubRoles[$app.'-admin'] = [
                'description' => sprintf('Admin access for %s', ucwords($app)),
                'roles' => [
                    $app => $defaultRoles[$app],
                ],
            ];
        }

        $defaultRolesWrapperRole = 'default-roles-'.$this->keycloakManager->getRealmName();
        $roleHierarchy = [
            KeycloakInterface::ROLE_ADMIN => [
                'description' => 'Can do anything',
                'roles' => $adminSubRoles,
            ],
            KeycloakInterface::ROLE_TECH => [
                'description' => 'Access to Dev/Ops tools',
                'roles' => [],
            ],
            $defaultRolesWrapperRole => [
                'roles' => $defaultRoles,
            ],
        ];
        $this->keycloakManager->createRoleHierarchy($roleHierarchy);
        $this->configureGroupAdminRole();

        $this->configureClients();

        // On an upgrade, an admin removed by the operator must not come back with the default password.
        if ($context->install) {
            $this->createDefaultAdmin($hasTestPreset);
        }

        if ($hasDevPreset) {
            $this->keycloakManager->createClient('postman', null, null, [
                'standardFlowEnabled' => false,
                'implicitFlowEnabled' => false,
                'directAccessGrantsEnabled' => true,
                'serviceAccountsEnabled' => false,
            ]);
        }

        if (
            $clientId = EnvHelper::getEnv('DATABOX_EXPOSE_INTEGRATION_CLIENT_ID')
        ) {
            $this->keycloakManager->createClient($clientId, null, null, [
                'standardFlowEnabled' => true,
                'implicitFlowEnabled' => false,
                'directAccessGrantsEnabled' => false,
                'serviceAccountsEnabled' => false,
                'rootUrl' => EnvHelper::getEnvOrThrow('DATABOX_API_URL'),
                'redirectUris' => [
                    EnvHelper::getEnvOrThrow('DATABOX_API_URL').'/*',
                ],
            ]);
        }

        $this->configureApiAudiences();
        $this->configureAdminApiAccess();
    }

    private function createDefaultAdmin(bool $hasTestPreset): void
    {
        $defaultAdminUsername = EnvHelper::getEnvOrThrow('DEFAULT_ADMIN_USERNAME');
        $defaultAdminEmail = EnvHelper::getEnv('DEFAULT_ADMIN_EMAIL') ?: $defaultAdminUsername;
        if (!str_contains($defaultAdminEmail, '@')) {
            $domain = EnvHelper::getEnvOrThrow('PHRASEA_DOMAIN');
            $defaultAdminEmail .= '@'.$domain;
        }

        $defaultAdmin = $this->keycloakManager->createUser([
            'username' => $defaultAdminUsername,
            'email' => $defaultAdminEmail,
            'enabled' => true,
            'emailVerified' => true,
            'firstName' => 'Admin',
            'lastName' => 'Admin',
            'credentials' => [[
                'type' => 'password',
                'value' => EnvHelper::getEnvOrThrow('DEFAULT_ADMIN_PASSWORD'),
                'temporary' => $hasTestPreset ? false : !EnvHelper::getBooleanEnv('KEYCLOAK_ADMIN_PASSWORD_IS_DEFINITIVE'),
            ]],
        ]);

        $this->keycloakManager->addRolesToUser($defaultAdmin['id'], [
            KeycloakInterface::ROLE_ADMIN,
            KeycloakInterface::ROLE_TECH,
        ]);
        $this->keycloakManager->addClientRolesToUser($defaultAdmin['id'], [
            'realm-admin',
        ]);
    }

    /**
     * Each API only accepts the access tokens whose audience ("aud" claim) includes the name of the
     * application ("databox", "expose", "uploader"; see JwtValidator of the auth bundle), but the ones of
     * its admin client itself. The client scope "<app>-api" of each API puts it there, through an audience
     * mapper (custom audience): the clients calling an API have its scope among their default ones.
     */
    private function configureApiAudiences(): void
    {
        foreach ($this->symfonyApplications as $app) {
            $scopeName = self::getApiScopeName($app);
            $this->keycloakManager->createScope($scopeName, [
                'description' => sprintf('Access to the %s API: audience of the access tokens', ucwords($app)),
                'attributes' => [
                    // Not mixed with the functional scopes of the "scope" claim
                    'include.in.token.scope' => 'false',
                ],
            ]);
            $scope = $this->keycloakManager->getScopeByName($scopeName);
            if (null === $scope) {
                throw new \InvalidArgumentException(sprintf('Scope named "%s" not found in client scopes', $scopeName));
            }

            $mapperName = 'audience';
            $mapperData = [
                'protocol' => 'openid-connect',
                'protocolMapper' => 'oidc-audience-mapper',
                'name' => $mapperName,
                'config' => [
                    'included.custom.audience' => $app,
                    'access.token.claim' => 'true',
                    'id.token.claim' => 'false',
                    'introspection.token.claim' => 'true',
                ],
            ];
            $protocolMapper = $this->keycloakManager->getClientScopeProtocolMapperByName($scope['id'], $mapperName);
            if (null === $protocolMapper) {
                $this->keycloakManager->addClientScopeProtocolMapper($scope['id'], $mapperData);
            } else {
                $this->keycloakManager->putClientScopeProtocolMapper($scope['id'], $protocolMapper['id'], $mapperData);
            }
        }

        foreach ($this->getApiAudienceClients() as $clientId => $apps) {
            $client = $this->keycloakManager->getClientByClientId($clientId);
            if (null === $client) {
                continue;
            }

            foreach ($apps as $app) {
                $this->keycloakManager->addScopeToClient(self::getApiScopeName($app), $client['id'], true);
            }
        }

        // The clients Databox creates for its integrations (CreateOAuthClientProcessor), whose tokens reach Expose
        foreach ($this->keycloakManager->getClientsByAttribute('phrasea.created_by', 'databox') as $client) {
            $this->keycloakManager->addScopeToClient(self::getApiScopeName('expose'), $client['id'], true);
        }
    }

    /**
     * The APIs each client calls with its access tokens, by client ID. The admin clients of the APIs are
     * accepted by their own API without audience.
     *
     * @return array<string, string[]>
     */
    private function getApiAudienceClients(): array
    {
        $clients = [];
        foreach ([
            [EnvHelper::getEnvOrThrow('DATABOX_CLIENT_ID'), ['databox']],
            [EnvHelper::getEnvOrThrow('EXPOSE_CLIENT_ID'), ['expose']],
            // The Uploader API forwards the token of the user to Databox
            [EnvHelper::getEnvOrThrow('UPLOADER_CLIENT_ID'), ['uploader', 'databox']],
            [EnvHelper::getEnvOrThrow('DASHBOARD_CLIENT_ID'), ['databox']],
            [EnvHelper::getEnv('DATABOX_DESKTOP_CLIENT_ID'), ['databox']],
            [EnvHelper::getEnv('INDEXER_DATABOX_CLIENT_ID'), ['databox']],
            [EnvHelper::getEnv('DATABOX_EXPOSE_INTEGRATION_CLIENT_ID'), ['expose']],
            // Created by the "dev" preset
            ['postman', ['databox', 'expose', 'uploader']],
        ] as [$clientId, $apps]) {
            if (empty($clientId)) {
                continue;
            }
            $clients[$clientId] = array_values(array_unique([...$clients[$clientId] ?? [], ...$apps]));
        }

        return $clients;
    }

    /**
     * Gives the client scope opening the Admin API of Keycloak to the clients whose access tokens reach it.
     * It grants no right by itself: the "realm-management" roles of the token owner still apply.
     */
    private function configureAdminApiAccess(): void
    {
        if (null === $this->keycloakManager->getScopeByName(KeycloakInterface::ADMIN_API_SCOPE)) {
            // Keycloak older than 26.8.2, which does not check the audience of these tokens
            return;
        }

        foreach ($this->getAdminApiClients() as $clientId) {
            $client = $this->keycloakManager->getClientByClientId($clientId);
            if (null === $client) {
                continue;
            }

            $this->keycloakManager->addScopeToClient(KeycloakInterface::ADMIN_API_SCOPE, $client['id'], true);
        }
    }

    /**
     * @return string[]
     */
    private function getAdminApiClients(): array
    {
        return array_values(array_unique([
            // Service accounts of the APIs: users and groups
            ...array_map(
                fn (string $app): string => EnvHelper::getEnvOrThrow(sprintf('%s_ADMIN_CLIENT_ID', strtoupper($app))),
                $this->symfonyApplications,
            ),
            // The APIs forward the token of the user to manage the groups and the OAuth clients
            ...array_map(
                fn (string $app): string => EnvHelper::getEnvOrThrow(sprintf('%s_CLIENT_ID', strtoupper($app))),
                $this->frontendApplications,
            ),
            // Created by the "dev" preset
            'postman',
        ]));
    }

    private static function getApiScopeName(string $app): string
    {
        return sprintf('%s-api', $app);
    }

    private function configureGroupAdminRole(): void
    {
        $this->keycloakManager->addClientRolesToRealmRole(
            KeycloakInterface::ROLE_GROUP_ADMIN,
            KeycloakInterface::REALM_MANAGEMENT_CLIENT_ID,
            KeycloakInterface::GROUP_ADMIN_CLIENT_ROLES,
        );
    }

    private function configureClients(): void
    {
        foreach ([
            'openid',
            'groups',
        ] as $scope) {
            $this->keycloakManager->createScope($scope, [
                'type' => 'default',
            ]);
        }

        $adminScopesRoleName = 'admin-scopes';
        $this->keycloakManager->createRole($adminScopesRoleName, 'Allows to get privileged scopes on clients (never turn this role to composite)');

        $globalScopes = $this->getGlobalsScopes();
        foreach ($globalScopes as $scope => $description) {
            $this->keycloakManager->createScope($scope, [
                'description' => $description,
            ]);
            $this->keycloakManager->removeCompositeRolesAssignedToScope($scope);
            $this->keycloakManager->assignRoleToScope($scope, $adminScopesRoleName);
        }

        $appScopes = $this->getAppScopes();
        foreach ($appScopes as $app => $scopes) {
            foreach ($scopes as $scope) {
                $this->keycloakManager->createScope($scope, [
                    'description' => sprintf('%s in %s', $scope, ucwords($app)),
                ]);

                $this->keycloakManager->removeCompositeRolesAssignedToScope($scope);
                $this->keycloakManager->assignRoleToScope($scope, $adminScopesRoleName);
            }
        }

        foreach ($this->symfonyApplications as $app) {
            $clientId = EnvHelper::getEnvOrThrow(sprintf('%s_ADMIN_CLIENT_ID', strtoupper($app)));
            $baseUri = EnvHelper::getEnvOrThrow(sprintf('%s_API_URL', strtoupper($app)));

            $clientData = $this->configureClient(
                $clientId,
                EnvHelper::getEnvOrThrow(sprintf('%s_ADMIN_CLIENT_SECRET', strtoupper($app))),
                $baseUri,
                [
                    'serviceAccountsEnabled' => true,
                ],
                redirectUris: [
                    $baseUri.'/admin/*',
                    $baseUri.'/bundles/apiplatform/swagger-ui/oauth2-redirect.html',
                ]
            );

            $roleName = sprintf('%s-admin', $app);
            $this->keycloakManager->addServiceAccountRealmRole($clientData, $roleName);

            $this->keycloakManager->addServiceAccountClientRole($clientData, 'view-users', 'realm-management');
            foreach ($this->getAdminClientServiceAccountRoles()[$app] ?? [] as $role) {
                $this->keycloakManager->addServiceAccountClientRole($clientData, $role, 'realm-management');
            }

            $globalScopes = $this->getGlobalsScopes();
            foreach ($globalScopes as $scope => $desc) {
                $this->keycloakManager->addScopeToClient($scope, $clientData['id'], false);
            }
            foreach ($appScopes[$app] ?? [] as $scope) {
                $this->keycloakManager->addScopeToClient($scope, $clientData['id'], false);
            }
        }

        foreach ($this->frontendApplications as $app) {
            $this->configureClient(
                EnvHelper::getEnvOrThrow(sprintf('%s_CLIENT_ID', strtoupper($app))),
                null,
                EnvHelper::getEnvOrThrow(sprintf('%s_CLIENT_URL', strtoupper($app))),
                [
                    'serviceAccountsEnabled' => false,
                ]
            );
        }

        if ($desktopClientId = EnvHelper::getEnv('DATABOX_DESKTOP_CLIENT_ID')) {
            // Native app (RFC 8252): authorization code + PKCE in the system browser, redirected to a
            // loopback port chosen at each login, which Keycloak ignores when matching 127.0.0.1.
            $clientData = $this->keycloakManager->createClient($desktopClientId, null, null, [
                'standardFlowEnabled' => true,
                'implicitFlowEnabled' => false,
                'directAccessGrantsEnabled' => false,
                'serviceAccountsEnabled' => false,
                'webOrigins' => [],
                'attributes' => [
                    'pkce.code.challenge.method' => 'S256',
                ],
            ], [
                'http://127.0.0.1/*',
            ]);
            foreach ([
                'openid',
                'profile',
            ] as $scope) {
                $this->keycloakManager->addScopeToClient($scope, $clientData['id'], true);
            }
        }

        if (EnvHelper::getEnv('INDEXER_DATABOX_CLIENT_ID')) {
            $clientData = $this->keycloakManager->createClient(
                EnvHelper::getEnvOrThrow('INDEXER_DATABOX_CLIENT_ID'),
                EnvHelper::getEnvOrThrow('INDEXER_DATABOX_CLIENT_SECRET'),
                null,
                [
                    'standardFlowEnabled' => false,
                    'implicitFlowEnabled' => false,
                    'directAccessGrantsEnabled' => false,
                    'serviceAccountsEnabled' => true,
                ],
            );
            $this->keycloakManager->addServiceAccountRealmRole($clientData, $adminScopesRoleName);

            $globalScopes = $this->getGlobalsScopes();
            foreach ($globalScopes as $scope => $desc) {
                $this->keycloakManager->addScopeToClient($scope, $clientData['id'], false);
            }
            foreach ($appScopes['databox'] as $scope) {
                $this->keycloakManager->addScopeToClient($scope, $clientData['id'], false);
            }
        }
    }

    private function getGlobalsScopes(): array
    {
        return [
            'admin' => 'Authorizes to do anything',
        ];
    }

    private function getAppScopes(): array
    {
        return [
            'databox' => array_merge([
            ], ...array_map(fn (string $ns): array => array_map(fn (string $p): string => $ns.':'.$p, [
                'create',
                'list',
                'read',
                'edit',
                'delete',
                'operator',
                'owner',
            ]), [
                'asset-data-template',
                'asset',
                'attribute-definition',
                'attribute-entity',
                'attribute-list',
                'attribute-policy',
                'basket',
                'collection',
                'entity-list',
                'rendition-definition',
                'rendition-policy',
                'rendition-rule',
                'integration',
                'workspace',
            ])),
            'expose' => [
                'publish',
            ],
            'uploader' => [
                'commit:list',
            ],
        ];
    }

    private function getAdminClientServiceAccountRoles(): array
    {
        return [
            'databox' => [
                'manage-users',
            ],
        ];
    }

    private function configureClient(
        string $clientId,
        ?string $clientSecret,
        string $baseUri,
        array $data = [],
        ?array $redirectUris = null,
    ): array {
        $clientData = $this->keycloakManager->createClient(
            $clientId,
            $clientSecret,
            $baseUri,
            $data,
            $redirectUris,
        );

        foreach ([
            'openid',
            'profile',
        ] as $scope) {
            $this->keycloakManager->addScopeToClient($scope, $clientData['id'], true);
        }

        return $clientData;
    }

    private function configureRealm(): void
    {
        $this->keycloakManager->createRealm();

        $this->keycloakManager->putRealm([
            'displayName' => 'Phrasea Identity',
            'displayNameHtml' => EnvHelper::getEnv('KC_REALM_HTML_DISPLAY_NAME', '<div class="kc-logo-text"><span>Phrasea Identity</span></div>'),
            'registrationAllowed' => EnvHelper::getBooleanEnv('KC_REALM_LOGIN_REGISTRATION_ALLOWED'),
            'resetPasswordAllowed' => EnvHelper::getBooleanEnv('KC_REALM_LOGIN_RESET_PASSWORD_ALLOWED', true),
            'rememberMe' => EnvHelper::getBooleanEnv('KC_REALM_LOGIN_REMEMBER_ME_ALLOWED', true),
            'loginWithEmailAllowed' => EnvHelper::getBooleanEnv('KC_REALM_LOGIN_WITH_EMAIL_ALLOWED', true),
            'verifyEmail' => EnvHelper::getBooleanEnv('KC_REALM_LOGIN_VERIFY_EMAIL_ALLOWED'),
            'registrationEmailAsUsername' => EnvHelper::getBooleanEnv('KC_REALM_LOGIN_EMAIL_AS_USERNAME'),
            'editUsernameAllowed' => EnvHelper::getBooleanEnv('KC_REALM_LOGIN_EDIT_USERNAME'),
            'bruteForceProtected' => true,
            'failureFactor' => '30',
            'bruteForceStrategy' => 'MULTIPLE',
            'permanentLockout' => false,
            'waitIncrementSeconds' => '60',
            'maxFailureWaitSeconds' => '900',
            'maxDeltaTimeSeconds' => '43200',
            'quickLoginCheckMilliSeconds' => '1000',
            'minimumQuickLoginWaitSeconds' => '60',
            'eventsEnabled' => EnvHelper::getBooleanEnv('KC_REALM_USER_EVENT_ENABLED'),
            'eventsExpiration' => EnvHelper::getEnv('KC_REALM_USER_EVENT_EXPIRATION', '604800'),
            'eventsListeners' => ['jboss-logging'],
            'adminEventsEnabled' => EnvHelper::getBooleanEnv('KC_REALM_ADMIN_EVENT_ENABLED'),
            'adminEventsDetailsEnabled' => true,
            'ssoSessionIdleTimeout' => EnvHelper::getEnv('KC_REALM_SSO_SESSION_IDLE_TIMEOUT', '1800'),
            'ssoSessionMaxLifespan' => EnvHelper::getEnv('KC_REALM_SSO_SESSION_MAX_LIFESPAN', '36000'),
            'clientSessionIdleTimeout' => EnvHelper::getEnv('KC_REALM_CLIENT_SESSION_IDLE_TIMEOUT', '1800'),
            'clientSessionMaxLifespan' => EnvHelper::getEnv('KC_REALM_CLIENT_SESSION_MAX_LIFESPAN', '36000'),
            'offlineSessionIdleTimeout' => EnvHelper::getEnv('KC_REALM_OFFLINE_SESSION_IDLE_TIMEOUT', '2592000'),
            'offlineSessionMaxLifespanEnabled' => (bool) EnvHelper::getEnv('KC_REALM_OFFLINE_SESSION_MAX_LIFESPAN'),
            'offlineSessionMaxLifespan' => EnvHelper::getEnv('KC_REALM_OFFLINE_SESSION_MAX_LIFESPAN', '7344000'),
            'internationalizationEnabled' => true,
            'supportedLocales' => (null != EnvHelper::getEnv('KC_REALM_SUPPORTED_LOCALES')) ? explode(',', EnvHelper::getEnv('KC_REALM_SUPPORTED_LOCALES')) : ['en'],
            'defaultLocale' => EnvHelper::getEnv('KC_REALM_DEFAULT_LOCALE', 'en'),
            'loginTheme' => 'phrasea',
            'smtpServer' => [
                'auth' => (bool) EnvHelper::getEnv('MAILER_USER'),
                'from' => EnvHelper::getEnv('MAIL_FROM') ?: 'noreply@phrasea.io',
                'fromDisplayName' => EnvHelper::getEnv('MAIL_FROM_DISPLAY_NAME') ?: 'Phrasea',
                'replyTo' => EnvHelper::getEnv('MAIL_REPLY_TO', ''),
                'replyToDisplayName' => EnvHelper::getEnv('MAIL_REPLY_TO_DISPLAY_NAME', ''),
                'envelopeFrom' => EnvHelper::getEnv('MAIL_ENVELOPE_FROM', ''),
                'host' => EnvHelper::getEnv('MAILER_HOST'),
                'port' => EnvHelper::getEnv('MAILER_PORT', '587'),
                'ssl' => EnvHelper::getBooleanEnv('MAILER_SSL'),
                'starttls' => EnvHelper::getBooleanEnv('MAILER_TLS'),
                'user' => EnvHelper::getEnv('MAILER_USER'),
                'password' => EnvHelper::getEnv('MAILER_PASSWORD'),
            ],
            'attributes' => [
                'adminEventsExpiration' => EnvHelper::getEnv('KC_REALM_ADMIN_EVENT_EXPIRATION', '604800'),
            ],
        ]);
    }

    private function configureDefaultClientScopes(): void
    {
        $this->configureRolesMapping();
        $this->configureGroupsMapping();
    }

    private function configureGroupsMapping(): void
    {
        $mainScopeName = 'groups';
        $this->keycloakManager->createScope($mainScopeName, [
            'type' => 'default',
            'description' => 'OpenID Connect scope for adding user groups to the access token',
            'attributes' => [
                'include.in.token.scope' => 'false',
            ],
        ]);
        $mainScope = $this->keycloakManager->getDefaultClientScopeByName($mainScopeName);

        if (null === $mainScope) {
            throw new \InvalidArgumentException(sprintf('Scope named "%s" not found in client scopes', $mainScopeName));
        }
        $scopeId = $mainScope['id'];

        $protocolMapper = $this->keycloakManager->getClientScopeProtocolMapperByName($scopeId, 'groups');
        $groupMapperData = [
            'protocol' => 'openid-connect',
            'protocolMapper' => 'oidc-group-uuid-mapper',
            'name' => 'groups',
            'config' => [
                'claim.name' => 'groups',
                'id.token.claim' => 'true',
                'access.token.claim' => 'true',
                'userinfo.token.claim' => 'true',
            ],
        ];
        if (null === $protocolMapper) {
            $this->keycloakManager->addClientScopeProtocolMapper($scopeId, $groupMapperData);
        } else {
            $this->keycloakManager->putClientScopeProtocolMapper($scopeId, $protocolMapper['id'], $groupMapperData);
        }
    }

    private function configureRolesMapping(): void
    {
        $rolesScope = $this->keycloakManager->getDefaultClientScopeByName('roles');
        if (null === $rolesScope) {
            throw new \InvalidArgumentException('Scope named "roles" not found in client scopes');
        }
        $scopeId = $rolesScope['id'];

        $protocolMapper = $this->keycloakManager->getClientScopeProtocolMapperByName($scopeId, 'realm roles');

        $rolesMapperData = [
            'protocol' => 'openid-connect',
            'protocolMapper' => 'oidc-usermodel-realm-role-mapper',
            'name' => 'realm roles',
            'config' => [
                'usermodel.realmRoleMapping.rolePrefix' => '',
                'multivalued' => 'true',
                'claim.name' => 'roles',
                'jsonType.label' => 'String',
                'id.token.claim' => 'false',
                'access.token.claim' => 'true',
                'userinfo.token.claim' => 'true',
                'user.attribute' => 'foo',
            ],
            'consentRequired' => false,
        ];
        if (null === $protocolMapper) {
            $this->keycloakManager->addClientScopeProtocolMapper($scopeId, $rolesMapperData);
        } else {
            $this->keycloakManager->putClientScopeProtocolMapper($scopeId, $protocolMapper['id'], $rolesMapperData);
        }
    }
}
