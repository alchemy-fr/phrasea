<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Platform;

use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use App\Entity\Core\Workspace;
use App\Entity\Integration\IntegrationData;
use App\Entity\Integration\IntegrationToken;
use App\Entity\Integration\WorkspaceIntegration;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Integration\Phrasea\FakePhraseaApis;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Integrations (/integrations): who sees and manages them, what they expose.
 *
 * Complements WorkspaceIntegrationTest (instance-wide integrations creation,
 * integration types items).
 */
final class IntegrationApiTest extends AbstractDataboxTestCase
{
    use IntegrationTestTrait;

    // The Uploader of the instance in the test environment (services_test.yaml)
    private const string UPLOADER_API_URL = 'https://api-uploader.phrasea.test';

    protected function tearDown(): void
    {
        FakePhraseaApis::reset();
        parent::tearDown();
    }

    public function testAWorkspaceOwnerCreatesAnIntegrationOfItsWorkspace(): void
    {
        $workspace = $this->createSharedWorkspace();

        $response = static::createClient()->request('POST', '/integrations', [
            'headers' => $this->headers(self::OWNER),
            'json' => [
                'integration' => 'remove.bg',
                'name' => 'Background remover',
                'workspace' => '/workspaces/'.$workspace->getId(),
                'public' => false,
                'config' => ['apiKey' => 'my-remove-bg-key'],
            ],
        ]);

        $this->assertResponseStatusCodeSame(201);
        $data = $response->toArray();
        $this->assertSame('remove.bg', $data['integration']);
        $this->assertSame('Remove BG', $data['integrationName']);
        $this->assertSame('Background remover', $data['name']);
        $this->assertSame($workspace->getId(), $data['workspace']['id']);
        $this->assertTrue($data['enabled']);
        $this->assertFalse($data['public']);
        // Defaults of the configuration tree are not stored, the given ones are
        $this->assertStringContainsString('apiKey: my-remove-bg-key', $data['configYaml']);

        $integration = $this->findIntegration($data['id']);
        $this->assertSame(self::OWNER, $integration->getOwnerId());
        $this->assertSame($workspace->getId(), $integration->getWorkspaceId());
    }

    public function testIntegrationTypesAreAddressedWithDashes(): void
    {
        $workspace = $this->createSharedWorkspace();

        $response = static::createClient()->request('POST', '/integrations', [
            'headers' => $this->headers(self::OWNER),
            'json' => [
                'integration' => 'remove--bg',
                'workspace' => '/workspaces/'.$workspace->getId(),
                'public' => true,
            ],
        ]);

        $this->assertResponseStatusCodeSame(201);
        $this->assertSame('remove.bg', $response->toArray()['integration']);
    }

    public function testAWorkspaceMemberCannotCreateAnIntegration(): void
    {
        $workspace = $this->createSharedWorkspace();

        static::createClient()->request('POST', '/integrations', [
            'headers' => $this->headers(self::MEMBER),
            'json' => [
                'integration' => 'remove.bg',
                'workspace' => '/workspaces/'.$workspace->getId(),
                'public' => true,
            ],
        ]);

        $this->assertResponseStatusCodeSame(403);
        $this->assertSame(0, self::getEntityManager()->getRepository(WorkspaceIntegration::class)->count(['integration' => 'remove.bg']));
    }

    /**
     * @return iterable<string, array{array<string, mixed>, int, string}>
     */
    public static function getInvalidIntegrations(): iterable
    {
        yield 'unknown integration type' => [['integration' => 'acme.unknown', 'public' => true], 422, 'config'];
        yield 'missing required option' => [['integration' => 'core.webhook', 'public' => false, 'config' => []], 422, 'config'];
        yield 'missing integration type' => [['public' => true], 422, 'integration'];
        yield 'missing public flag' => [['integration' => 'remove.bg'], 422, 'public'];
    }

    /**
     * @param array<string, mixed> $payload
     */
    #[DataProvider('getInvalidIntegrations')]
    public function testInvalidIntegrationsAreRejected(array $payload, int $expectedCode, string $path): void
    {
        $workspace = $this->createSharedWorkspace();

        $response = static::createClient()->request('POST', '/integrations', [
            'headers' => $this->headers(self::OWNER),
            'json' => [
                'workspace' => '/workspaces/'.$workspace->getId(),
                ...$payload,
            ],
        ]);

        $this->assertResponseStatusCodeSame($expectedCode);
        $this->assertContains($path, array_column($response->toArray(false)['violations'], 'propertyPath'));
    }

    public function testAnInvalidYamlConfigurationIsRejected(): void
    {
        $workspace = $this->createSharedWorkspace();

        $response = static::createClient()->request('POST', '/integrations', [
            'headers' => $this->headers(self::OWNER),
            'json' => [
                'integration' => 'remove.bg',
                'workspace' => '/workspaces/'.$workspace->getId(),
                'public' => true,
                'configYaml' => "apiKey: [unclosed\n",
            ],
        ]);

        $this->assertResponseStatusCodeSame(400);
        $this->assertStringContainsString('Invalid YAML configuration', $response->toArray(false)['description']);
    }

    /**
     * @return iterable<string, array{string, array<string, mixed>, string}>
     */
    public static function getInvalidConfigurations(): iterable
    {
        yield 'out of range option' => ['core.face_recognition', ['attribute' => 'faces', 'minConfidence' => 2], 'config.minConfidence'];
        yield 'nested option' => ['remove.bg', ['budgetLimit' => ['limit' => 'abc']], 'config.budgetLimit.limit'];
        yield 'missing workspace resource' => ['core.face_recognition', ['attribute' => 'faces'], 'config.attribute'];
        yield 'missing required option' => ['core.webhook', [], 'config'];
        yield 'missing rendition' => ['core.similarity', [], 'config'];
        yield 'URL referring to a variable' => ['phrasea.uploader', ['baseUrl' => 'https://${UPLOADER_HOST}/api'], 'config.baseUrl'];
        yield 'URL referring to a variable, former syntax' => ['core.webhook', ['url' => 'https://hook.test/?key=$AWS_ACCESS_KEY_SECRET'], 'config.url'];
    }

    /**
     * @param array<string, mixed> $config
     */
    #[DataProvider('getInvalidConfigurations')]
    public function testConfigurationViolationsPointToTheOption(string $type, array $config, string $path): void
    {
        $workspace = $this->createSharedWorkspace();

        $response = static::createClient()->request('POST', '/integrations', [
            'headers' => $this->headers(self::OWNER),
            'json' => [
                'integration' => $type,
                'workspace' => '/workspaces/'.$workspace->getId(),
                'public' => false,
                'config' => $config,
            ],
        ]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame([$path], array_column($response->toArray(false)['violations'], 'propertyPath'));
    }

    /**
     * @return iterable<string, array{string, string, string, string|null}>
     */
    public static function getPhraseaApiAnswers(): iterable
    {
        yield 'Uploader answering as Databox' => ['phrasea.uploader', self::UPLOADER_API_URL, 'databox', 'The URL answers as the Databox API, not the Uploader API: set the base URL of the Uploader API.'];
        yield 'Uploader answering as Uploader' => ['phrasea.uploader', self::UPLOADER_API_URL, 'uploader', null];
        yield 'Expose answering as Uploader' => ['phrasea.expose', self::EXPOSE_CONFIG['baseUrl'], 'uploader', 'The URL answers as the Uploader API, not the Expose API: set the base URL of the Expose API.'];
        yield 'Expose answering as Expose' => ['phrasea.expose', self::EXPOSE_CONFIG['baseUrl'], 'expose', null];
    }

    /**
     * The base URL of an Uploader or Expose integration must be the API of that application.
     */
    #[DataProvider('getPhraseaApiAnswers')]
    public function testTheBaseUrlMustBeTheApiOfTheExpectedApplication(string $type, string $baseUrl, string $answeredApp, ?string $violation): void
    {
        FakePhraseaApis::answerAsApp($baseUrl, $answeredApp);
        $payload = 'phrasea.expose' === $type
            // Instance-wide, as set up by an administrator
            ? ['config' => self::EXPOSE_CONFIG]
            : ['config' => ['baseUrl' => $baseUrl], 'workspace' => '/workspaces/'.$this->createSharedWorkspace()->getId()];

        $response = static::createClient()->request('POST', '/integrations', [
            'headers' => $this->headers('phrasea.expose' === $type ? KeycloakClientTestMock::ADMIN_UID : self::OWNER),
            'json' => [
                'integration' => $type,
                'public' => false,
                ...$payload,
            ],
        ]);

        if (null === $violation) {
            $this->assertResponseStatusCodeSame(201);

            return;
        }

        $this->assertResponseStatusCodeSame(422);
        $violations = $response->toArray(false)['violations'];
        $this->assertSame(['config.baseUrl'], array_column($violations, 'propertyPath'));
        $this->assertSame([$violation], array_column($violations, 'message'));
    }

    public function testAPhraseaApiOlderThanTheAppFieldIsRefused(): void
    {
        FakePhraseaApis::answer(self::UPLOADER_API_URL, 200, '{"version":"5.0.0","commit":null}');
        $workspace = $this->createSharedWorkspace();

        $response = static::createClient()->request('POST', '/integrations', [
            'headers' => $this->headers(self::OWNER),
            'json' => [
                'integration' => 'phrasea.uploader',
                'workspace' => '/workspaces/'.$workspace->getId(),
                'public' => false,
                'config' => ['baseUrl' => self::UPLOADER_API_URL.'/'],
            ],
        ]);

        $this->assertResponseStatusCodeSame(422);
        $this->assertSame(['config.baseUrl'], array_column($response->toArray(false)['violations'], 'propertyPath'));
    }

    public function testAnUnreachableApiIsNotChecked(): void
    {
        FakePhraseaApis::answer(self::UPLOADER_API_URL, 503, 'Service Unavailable');
        $workspace = $this->createSharedWorkspace();

        static::createClient()->request('POST', '/integrations', [
            'headers' => $this->headers(self::OWNER),
            'json' => [
                'integration' => 'phrasea.uploader',
                'workspace' => '/workspaces/'.$workspace->getId(),
                'public' => false,
                'config' => ['baseUrl' => self::UPLOADER_API_URL],
            ],
        ]);

        $this->assertResponseStatusCodeSame(201);
    }

    public function testTheConfigurationIsOnlyShownToWhoCanEditTheIntegration(): void
    {
        $workspace = $this->createSharedWorkspace();
        $integration = $this->createIntegration($workspace, 'remove.bg', ['apiKey' => 'super-secret-key'], public: true);
        $id = $integration->getId();

        $response = static::createClient()->request('GET', '/integrations/'.$id, [
            'headers' => $this->headers(self::OWNER),
        ]);
        $this->assertResponseIsSuccessful();
        $data = $response->toArray();
        $this->assertStringContainsString('super-secret-key', $data['configYaml']);
        $this->assertSame(['apiKey' => 'super-secret-key'], $data['configValues']);
        $this->assertSame(['use' => true, 'interact' => true], $data['capabilities']);

        $response = static::createClient()->request('GET', '/integrations/'.$id, [
            'headers' => $this->headers(self::MEMBER),
        ]);
        $this->assertResponseIsSuccessful();
        $data = $response->toArray();
        $this->assertArrayNotHasKey('configYaml', $data);
        $this->assertArrayNotHasKey('configValues', $data);
        $this->assertArrayNotHasKey('lastErrors', $data);
        // Only the client configuration is exposed (none for remove.bg)
        $this->assertSame([], $data['config']);
        $this->assertStringNotContainsString('super-secret-key', $response->getContent());
        // A public integration can be used, but interacting requires CHILD_EDIT
        $this->assertSame(['use' => true, 'interact' => false], $data['capabilities']);
    }

    public function testInteractingWithAPublicIntegrationIsGrantedByChildEdit(): void
    {
        $workspace = $this->createSharedWorkspace();
        $integration = $this->createIntegration($workspace, 'remove.bg', public: true);
        $this->grantUserOnObject(self::MEMBER, $integration, PermissionInterface::CHILD_EDIT);

        $response = static::createClient()->request('GET', '/integrations/'.$integration->getId(), [
            'headers' => $this->headers(self::MEMBER),
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSame(['use' => true, 'interact' => true], $response->toArray()['capabilities']);
    }

    public function testThePrivateIntegrationsOfAWorkspaceAreListedToItsEditorsOnly(): void
    {
        $workspace = $this->createSharedWorkspace();
        $public = $this->createIntegration($workspace, 'remove.bg', public: true, name: 'Public');
        $private = $this->createIntegration($workspace, 'remove.bg', public: false, name: 'Private');
        $granted = $this->createIntegration($workspace, 'remove.bg', public: false, name: 'Granted');
        $this->grantUserOnObject(self::MEMBER, $granted, PermissionInterface::VIEW);
        $iri = '/workspaces/'.$workspace->getId();

        $mine = [$public->getId(), $private->getId(), $granted->getId()];

        $this->assertEqualsCanonicalizing(
            $mine,
            array_intersect($this->listIntegrationIds(self::OWNER, ['workspace' => $iri]), $mine),
        );
        $this->assertEqualsCanonicalizing(
            [$public->getId(), $granted->getId()],
            array_intersect($this->listIntegrationIds(self::MEMBER, ['workspace' => $iri]), $mine),
        );
        // The core integrations set up with the workspace follow the same rule:
        // the private "read metadata" one is hidden from the member
        $ownerTypes = $this->listIntegrationTypes(self::OWNER, ['workspace' => $iri]);
        $memberTypes = $this->listIntegrationTypes(self::MEMBER, ['workspace' => $iri]);
        $this->assertContains('core.read_metadata', $ownerTypes);
        $this->assertNotContains('core.read_metadata', $memberTypes);
        $this->assertContains('core.rendition', $memberTypes);
    }

    public function testIntegrationsOfAnInaccessibleWorkspaceAreNotListed(): void
    {
        $visible = $this->createSharedWorkspace();
        $hidden = $this->createOtherWorkspace();
        $visibleIntegration = $this->createIntegration($visible, 'remove.bg', public: true);
        $hiddenIntegration = $this->createIntegration($hidden, 'remove.bg', public: true);
        $global = $this->createIntegration(null, 'phrasea.expose', self::EXPOSE_CONFIG, public: true, ownerId: KeycloakClientTestMock::ADMIN_UID);
        $privateGlobal = $this->createIntegration(null, 'phrasea.expose', self::EXPOSE_CONFIG, public: false, ownerId: KeycloakClientTestMock::ADMIN_UID);

        $ids = $this->listIntegrationIds(self::MEMBER);
        $this->assertContains($visibleIntegration->getId(), $ids);
        $this->assertContains($global->getId(), $ids);
        $this->assertNotContains($hiddenIntegration->getId(), $ids);
        $this->assertNotContains($privateGlobal->getId(), $ids);

        static::createClient()->request('GET', '/integrations', [
            'headers' => $this->headers(self::MEMBER),
            'query' => ['workspace' => '/workspaces/'.$hidden->getId()],
        ]);
        $this->assertResponseStatusCodeSame(403);

        // Admins list everything of any workspace…
        $ids = $this->listIntegrationIds(KeycloakClientTestMock::ADMIN_UID, ['workspace' => '/workspaces/'.$hidden->getId()]);
        $this->assertContains($hiddenIntegration->getId(), $ids);
        // …and all the instance-wide ones
        $ids = $this->listIntegrationIds(KeycloakClientTestMock::ADMIN_UID, ['global' => 1]);
        $this->assertEqualsCanonicalizing([$global->getId(), $privateGlobal->getId()], $ids);
        // Without filter, the listing is limited to the workspaces they belong to, even for admins
        $this->assertNotContains($hiddenIntegration->getId(), $this->listIntegrationIds(KeycloakClientTestMock::ADMIN_UID));
    }

    public function testAnonymousListsNothing(): void
    {
        $this->createIntegration(null, 'phrasea.expose', self::EXPOSE_CONFIG, public: true, ownerId: KeycloakClientTestMock::ADMIN_UID);

        $response = static::createClient()->request('GET', '/integrations');

        $this->assertResponseIsSuccessful();
        $this->assertSame(0, $response->toArray()['totalItems']);
    }

    public function testAnOAuthClientWithoutTheListScopeListsNothing(): void
    {
        $workspace = $this->createSharedWorkspace();
        $this->createIntegration($workspace, 'remove.bg', public: true);
        $this->createIntegration(null, 'phrasea.expose', self::EXPOSE_CONFIG, public: true, ownerId: KeycloakClientTestMock::ADMIN_UID);

        foreach (['', 'workspace:read integration:read'] as $scope) {
            foreach ([[], ['workspace' => '/workspaces/'.$workspace->getId()], ['global' => 1]] as $query) {
                $response = static::createClient()->request('GET', '/integrations', [
                    'headers' => $this->clientHeaders($scope),
                    'query' => $query,
                ]);

                $this->assertResponseIsSuccessful();
                $this->assertSame(0, $response->toArray()['totalItems']);
            }
        }
    }

    public function testAnAdminOAuthClientListsEveryIntegrationOfAWorkspace(): void
    {
        $workspace = $this->createSharedWorkspace();
        $other = $this->createOtherWorkspace();
        $public = $this->createIntegration($workspace, 'remove.bg', ['apiKey' => 'public-key'], public: true, name: 'Public');
        $private = $this->createIntegration($workspace, 'remove.bg', ['apiKey' => 'private-key'], public: false, name: 'Private');
        $private->setIf('asset.getSource() != null');
        self::getEntityManager()->flush();
        $otherIntegration = $this->createIntegration($other, 'remove.bg', public: true, ownerId: 'someone-else');
        $global = $this->createIntegration(null, 'phrasea.expose', self::EXPOSE_CONFIG, public: true, ownerId: KeycloakClientTestMock::ADMIN_UID);

        $integrations = $this->listIntegrationsAsClient('admin', ['workspace' => '/workspaces/'.$workspace->getId()]);

        $this->assertArrayHasKey($public->getId(), $integrations);
        $this->assertArrayHasKey($private->getId(), $integrations);
        $this->assertArrayNotHasKey($otherIntegration->getId(), $integrations);
        $this->assertArrayNotHasKey($global->getId(), $integrations);
        $this->assertSame([$workspace->getId()], array_values(array_unique(array_map(
            fn (array $integration): string => $integration['workspace']['id'],
            $integrations,
        ))));
        // The private integrations set up with the workspace are listed too
        $this->assertContains('core.read_metadata', array_column($integrations, 'integration'));
        $this->assertSame('asset.getSource() != null', $integrations[$private->getId()]['if']);
        $this->assertSame(['apiKey' => 'private-key'], $integrations[$private->getId()]['configValues']);
        $this->assertSame(['apiKey' => 'public-key'], $integrations[$public->getId()]['configValues']);
    }

    public function testAnOAuthClientListsTheIntegrationsOfAWorkspaceWithTheListScope(): void
    {
        $workspace = $this->createSharedWorkspace();
        $public = $this->createIntegration($workspace, 'remove.bg', ['apiKey' => 'public-key'], public: true, name: 'Public');
        $private = $this->createIntegration($workspace, 'remove.bg', ['apiKey' => 'private-key'], public: false, name: 'Private');
        $query = ['workspace' => '/workspaces/'.$workspace->getId()];

        $integrations = $this->listIntegrationsAsClient('integration:list workspace:read', $query);

        $this->assertEqualsCanonicalizing(
            array_keys($this->listIntegrationsAsClient('admin', $query)),
            array_keys($integrations),
        );
        $this->assertArrayHasKey($public->getId(), $integrations);
        $this->assertArrayHasKey($private->getId(), $integrations);
        // The stored configuration is for who may edit the integration
        foreach ($integrations as $integration) {
            $this->assertArrayNotHasKey('configValues', $integration);
            $this->assertArrayNotHasKey('configYaml', $integration);
        }

        $this->assertSame(
            ['apiKey' => 'private-key'],
            $this->listIntegrationsAsClient('integration:list integration:edit workspace:read', $query)[$private->getId()]['configValues'],
        );

        // Listing does not give access to the workspace
        static::createClient()->request('GET', '/integrations', [
            'headers' => $this->clientHeaders('integration:list'),
            'query' => $query,
        ]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testAnAdminOAuthClientListsTheInstanceWideAndTheUnfilteredIntegrations(): void
    {
        $workspace = $this->createSharedWorkspace();
        $other = $this->createOtherWorkspace();
        $deleted = $this->createWorkspace(['ownerId' => self::OWNER, 'name' => 'Deleted', 'slug' => 'deleted']);
        $private = $this->createIntegration($workspace, 'remove.bg', public: false);
        $otherIntegration = $this->createIntegration($other, 'remove.bg', public: false, ownerId: 'someone-else');
        $deletedIntegration = $this->createIntegration($deleted, 'remove.bg', public: true);
        $global = $this->createIntegration(null, 'phrasea.expose', self::EXPOSE_CONFIG, public: true, ownerId: KeycloakClientTestMock::ADMIN_UID);
        $privateGlobal = $this->createIntegration(null, 'phrasea.expose', self::EXPOSE_CONFIG, public: false, ownerId: KeycloakClientTestMock::ADMIN_UID);
        $ids = [$private->getId(), $otherIntegration->getId(), $deletedIntegration->getId(), $global->getId(), $privateGlobal->getId()];

        $em = self::getEntityManager();
        $em->find(Workspace::class, $deleted->getId())->setDeletedAt(new \DateTimeImmutable());
        $em->flush();

        $this->assertEqualsCanonicalizing(
            [$global->getId(), $privateGlobal->getId()],
            array_keys($this->listIntegrationsAsClient('admin', ['global' => 1])),
        );
        $this->assertEqualsCanonicalizing(
            [$global->getId(), $privateGlobal->getId()],
            array_keys($this->listIntegrationsAsClient('integration:list', ['global' => 1])),
        );

        // Without filter: the instance-wide integrations and those of every workspace that is not deleted
        foreach (['admin', 'integration:list workspace:read', 'integration:list workspace:edit'] as $scope) {
            $this->assertEqualsCanonicalizing(
                [$private->getId(), $otherIntegration->getId(), $global->getId(), $privateGlobal->getId()],
                array_values(array_intersect($ids, array_keys($this->listIntegrationsAsClient($scope, ['limit' => 100])))),
            );
        }
    }

    public function testAnOAuthClientListsWithoutFilterTheIntegrationsOfTheWorkspacesItMayRead(): void
    {
        $workspace = $this->createSharedWorkspace();
        $public = $this->createWorkspace(['ownerId' => self::OWNER, 'name' => 'Public', 'slug' => 'public', 'public' => true]);
        $deleted = $this->createWorkspace(['ownerId' => self::OWNER, 'name' => 'Deleted', 'slug' => 'deleted', 'public' => true]);
        $private = $this->createIntegration($workspace, 'remove.bg', public: false);
        $shared = $this->createIntegration($workspace, 'remove.bg', public: true, name: 'Shared');
        $ofPublic = $this->createIntegration($public, 'remove.bg', public: false);
        $ofDeleted = $this->createIntegration($deleted, 'remove.bg', public: true);
        $global = $this->createIntegration(null, 'phrasea.expose', self::EXPOSE_CONFIG, public: true, ownerId: KeycloakClientTestMock::ADMIN_UID);
        $privateGlobal = $this->createIntegration(null, 'phrasea.expose', self::EXPOSE_CONFIG, public: false, ownerId: KeycloakClientTestMock::ADMIN_UID);
        $ids = [$private->getId(), $shared->getId(), $ofPublic->getId(), $ofDeleted->getId(), $global->getId(), $privateGlobal->getId()];

        $em = self::getEntityManager();
        $em->find(Workspace::class, $deleted->getId())->setDeletedAt(new \DateTimeImmutable());
        $em->flush();

        $integrations = $this->listIntegrationsAsClient('integration:list', ['limit' => 100]);

        // As with the workspace filter, the list scope alone only reaches the public workspaces
        $this->assertEqualsCanonicalizing(
            [$ofPublic->getId(), $global->getId(), $privateGlobal->getId()],
            array_values(array_intersect($ids, array_keys($integrations))),
        );
        $this->assertSame([$public->getId()], array_values(array_unique(array_filter(array_map(
            fn (array $integration): ?string => $integration['workspace']['id'] ?? null,
            $integrations,
        )))));
        $this->assertArrayHasKey(
            $ofPublic->getId(),
            $this->listIntegrationsAsClient('integration:list', ['workspace' => '/workspaces/'.$public->getId()]),
        );
    }

    public function testAnIntegrationNameIsUniqueInItsWorkspaceForItsType(): void
    {
        $workspace = $this->createSharedWorkspace();
        $other = $this->createWorkspace(['ownerId' => self::OWNER, 'name' => 'Second', 'slug' => 'second']);
        $payload = [
            'integration' => 'remove.bg',
            'name' => 'Background remover',
            'workspace' => '/workspaces/'.$workspace->getId(),
            'public' => false,
        ];
        $post = fn (array $json) => static::createClient()->request('POST', '/integrations', [
            'headers' => $this->headers(self::OWNER),
            'json' => $json,
        ]);

        $post($payload);
        $this->assertResponseStatusCodeSame(201);

        $response = $post($payload);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame(['name'], array_column($response->toArray(false)['violations'], 'propertyPath'));

        // The same name is free for another type, in another workspace and for the unnamed integrations
        $post(['integration' => 'tui.photo-editor'] + $payload);
        $this->assertResponseStatusCodeSame(201);
        $post(['workspace' => '/workspaces/'.$other->getId()] + $payload);
        $this->assertResponseStatusCodeSame(201);
        unset($payload['name']);
        $post($payload);
        $this->assertResponseStatusCodeSame(201);
        $post($payload);
        $this->assertResponseStatusCodeSame(201);
    }

    public function testAnIntegrationCannotBeRenamedToATakenName(): void
    {
        $workspace = $this->createSharedWorkspace();
        $this->createIntegration($workspace, 'remove.bg', name: 'Taken');
        $integration = $this->createIntegration($workspace, 'remove.bg', name: 'Mine');
        $id = $integration->getId();
        $patch = fn (string $name) => static::createClient()->request('PATCH', '/integrations/'.$id, [
            'headers' => ['Content-Type' => 'application/merge-patch+json'] + $this->headers(self::OWNER),
            'json' => ['integration' => 'remove.bg', 'name' => $name],
        ]);

        $response = $patch('Taken');
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame(['name'], array_column($response->toArray(false)['violations'], 'propertyPath'));
        $this->assertSame('Mine', $this->findIntegration($id)->getName());

        // Its own name is not a duplicate
        $patch('Mine');
        $this->assertResponseIsSuccessful();
        $patch('Free');
        $this->assertResponseIsSuccessful();
        $this->assertSame('Free', $this->findIntegration($id)->getName());
    }

    public function testIntegrationsAreFilteredByContextAndState(): void
    {
        $workspace = $this->createSharedWorkspace();
        $expose = $this->createIntegration($workspace, 'phrasea.expose', self::EXPOSE_CONFIG, public: true);
        $tui = $this->createIntegration($workspace, 'tui.photo-editor', public: true);
        $disabled = $this->createIntegration($workspace, 'tui.photo-editor', public: true, enabled: false);
        $iri = '/workspaces/'.$workspace->getId();

        $this->assertSame([$expose->getId()], $this->listIntegrationIds(self::OWNER, ['workspace' => $iri, 'context' => 'basket']));
        $this->assertEqualsCanonicalizing(
            [$tui->getId(), $disabled->getId()],
            $this->listIntegrationIds(self::OWNER, ['workspace' => $iri, 'context' => 'asset-view']),
        );
        $this->assertSame([$tui->getId()], $this->listIntegrationIds(self::OWNER, ['workspace' => $iri, 'context' => 'asset-view', 'enabled' => 1]));
        $this->assertSame([$disabled->getId()], $this->listIntegrationIds(self::OWNER, ['workspace' => $iri, 'enabled' => 0]));

        $response = static::createClient()->request('GET', '/integrations', [
            'headers' => $this->headers(self::OWNER),
            'query' => ['context' => 'nowhere'],
        ]);
        $this->assertResponseStatusCodeSame(400);
        $this->assertSame('Invalid context "nowhere"', $response->toArray(false)['description']);
    }

    public function testAnIntegrationOfAnotherWorkspaceCannotBeRead(): void
    {
        $hidden = $this->createOtherWorkspace();
        $integration = $this->createIntegration($hidden, 'remove.bg', ['apiKey' => 'k'], public: false, ownerId: 'someone-else');

        static::createClient()->request('GET', '/integrations/'.$integration->getId(), [
            'headers' => $this->headers(self::MEMBER),
        ]);

        $this->assertResponseStatusCodeSame(403);
    }

    public function testEditorsUpdateTheIntegration(): void
    {
        $workspace = $this->createSharedWorkspace();
        $integration = $this->createIntegration($workspace, 'remove.bg', ['apiKey' => 'k1'], public: false);
        $id = $integration->getId();

        $response = static::createClient()->request('PATCH', '/integrations/'.$id, [
            'headers' => ['Content-Type' => 'application/merge-patch+json'] + $this->headers(self::OWNER),
            'json' => [
                'integration' => 'remove.bg',
                'name' => 'Renamed',
                'enabled' => false,
                'configYaml' => "apiKey: k2\nprocessIncoming: true\n",
                'if' => 'asset.getSource() != null',
            ],
        ]);

        $this->assertResponseIsSuccessful();
        $data = $response->toArray();
        $this->assertSame('Renamed', $data['name']);
        $this->assertFalse($data['enabled']);
        $this->assertSame('asset.getSource() != null', $data['if']);

        $integration = $this->findIntegration($id);
        $this->assertSame('Renamed', $integration->getName());
        $this->assertFalse($integration->isEnabled());
        $this->assertSame('k2', $integration->getConfig()['apiKey']);
        $this->assertTrue($integration->getConfig()['processIncoming']);
        // The workspace cannot be changed
        $this->assertSame($workspace->getId(), $integration->getWorkspaceId());
    }

    public function testMembersCannotUpdateNorDeleteTheIntegration(): void
    {
        $workspace = $this->createSharedWorkspace();
        $integration = $this->createIntegration($workspace, 'remove.bg', public: true);
        $id = $integration->getId();

        static::createClient()->request('PATCH', '/integrations/'.$id, [
            'headers' => ['Content-Type' => 'application/merge-patch+json'] + $this->headers(self::MEMBER),
            'json' => ['integration' => 'remove.bg', 'name' => 'Hacked'],
        ]);
        $this->assertResponseStatusCodeSame(403);

        static::createClient()->request('DELETE', '/integrations/'.$id, [
            'headers' => $this->headers(self::MEMBER),
        ]);
        $this->assertResponseStatusCodeSame(403);

        $this->assertNotSame('Hacked', $this->findIntegration($id)?->getName());
    }

    public function testIntegrationAclDelegateEditionAndDeletion(): void
    {
        $workspace = $this->createSharedWorkspace();
        $integration = $this->createIntegration($workspace, 'remove.bg', public: true);
        $this->grantUserOnObject(self::MEMBER, $integration, PermissionInterface::EDIT | PermissionInterface::DELETE);
        $id = $integration->getId();

        static::createClient()->request('PATCH', '/integrations/'.$id, [
            'headers' => ['Content-Type' => 'application/merge-patch+json'] + $this->headers(self::MEMBER),
            'json' => ['integration' => 'remove.bg', 'name' => 'Delegated'],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSame('Delegated', $this->findIntegration($id)->getName());

        static::createClient()->request('DELETE', '/integrations/'.$id, [
            'headers' => $this->headers(self::MEMBER),
        ]);
        $this->assertResponseStatusCodeSame(204);
        $this->assertNull($this->findIntegration($id));
    }

    public function testNeedsCannotBeCircular(): void
    {
        $workspace = $this->createSharedWorkspace();
        $a = $this->createIntegration($workspace, 'remove.bg', public: true, name: 'A');
        $b = $this->createIntegration($workspace, 'remove.bg', public: true, name: 'B');
        $aIri = '/integrations/'.$a->getId();
        $bIri = '/integrations/'.$b->getId();

        $response = static::createClient()->request('PATCH', $aIri, [
            'headers' => ['Content-Type' => 'application/merge-patch+json'] + $this->headers(self::OWNER),
            'json' => ['integration' => 'remove.bg', 'needs' => [$bIri]],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSame([$bIri], $response->toArray()['needs']);

        $response = static::createClient()->request('PATCH', $bIri, [
            'headers' => ['Content-Type' => 'application/merge-patch+json'] + $this->headers(self::OWNER),
            'json' => ['integration' => 'remove.bg', 'needs' => [$aIri]],
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Circular Needs detected', $response->toArray(false)['violations'][0]['message']);

        $response = static::createClient()->request('PATCH', $bIri, [
            'headers' => ['Content-Type' => 'application/merge-patch+json'] + $this->headers(self::OWNER),
            'json' => ['integration' => 'remove.bg', 'needs' => [$bIri]],
        ]);
        $this->assertResponseStatusCodeSame(422);
        $this->assertSame('Cannot reference itself', $response->toArray(false)['violations'][0]['message']);
    }

    public function testDeletingAnIntegrationDeletesItsDataAndTokens(): void
    {
        $workspace = $this->createSharedWorkspace();
        $integration = $this->createIntegration($workspace, 'remove.bg', public: true);
        $data = $this->createIntegrationData($integration, self::OWNER);
        $token = $this->createIntegrationToken($integration, self::OWNER);
        $id = $integration->getId();
        // Start from a fresh entity manager: the integration created above
        // does not know its data and tokens
        self::getEntityManager()->clear();

        static::createClient()->request('DELETE', '/integrations/'.$id, [
            'headers' => $this->headers(self::OWNER),
        ]);

        $this->assertResponseStatusCodeSame(204);
        $this->assertNull($this->findIntegration($id));
        $em = self::getEntityManager();
        $this->assertNull($em->find(IntegrationToken::class, $token->getId()));
        $this->assertNull($em->find(IntegrationData::class, $data->getId()));
    }

    public function testInstanceWideIntegrationsAreManagedByAdminsOnly(): void
    {
        $global = $this->createIntegration(null, 'phrasea.expose', self::EXPOSE_CONFIG, public: true, ownerId: KeycloakClientTestMock::ADMIN_UID);
        $id = $global->getId();

        $response = static::createClient()->request('GET', '/integrations/'.$id, [
            'headers' => $this->headers(self::MEMBER),
        ]);
        $this->assertResponseIsSuccessful();
        $data = $response->toArray();
        $this->assertArrayNotHasKey('configYaml', $data);
        $this->assertSame([], $data['config']);
        $this->assertStringNotContainsString('api-expose.phrasea.test', $response->getContent());

        static::createClient()->request('PATCH', '/integrations/'.$id, [
            'headers' => ['Content-Type' => 'application/merge-patch+json'] + $this->headers(self::MEMBER),
            'json' => ['integration' => 'phrasea.expose', 'name' => 'Mine'],
        ]);
        $this->assertResponseStatusCodeSame(403);

        static::createClient()->request('DELETE', '/integrations/'.$id, [
            'headers' => $this->headers(self::MEMBER),
        ]);
        $this->assertResponseStatusCodeSame(403);

        static::createClient()->request('PATCH', '/integrations/'.$id, [
            'headers' => ['Content-Type' => 'application/merge-patch+json'] + $this->headers(KeycloakClientTestMock::ADMIN_UID),
            'json' => ['integration' => 'phrasea.expose', 'name' => 'Expose prod'],
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertSame('Expose prod', $this->findIntegration($id)->getName());
    }

    public function testTheIntegrationOnlyShowsTheValidTokensOfTheCurrentUser(): void
    {
        $workspace = $this->createSharedWorkspace();
        $integration = $this->createIntegration($workspace, 'remove.bg', public: true);
        $this->createIntegrationToken($integration, self::OWNER);
        $this->createIntegrationToken($integration, self::OWNER, expiresAt: '-1 hour');
        $this->createIntegrationToken($integration, self::MEMBER);
        $this->createIntegrationToken($integration, null);

        $response = static::createClient()->request('GET', '/integrations/'.$integration->getId(), [
            'headers' => $this->headers(self::OWNER),
        ]);

        $this->assertResponseIsSuccessful();
        $tokens = $response->toArray()['tokens'];
        $this->assertCount(2, $tokens);
        $this->assertEqualsCanonicalizing([self::OWNER, null], array_map(fn (array $t): ?string => $t['userId'] ?? null, $tokens));
        foreach ($tokens as $token) {
            $this->assertFalse($token['expired']);
        }
        // The OAuth tokens themselves never leave the server
        $this->assertStringNotContainsString(self::SECRET_ACCESS_TOKEN, $response->getContent());
        $this->assertStringNotContainsString(self::SECRET_REFRESH_TOKEN, $response->getContent());
    }

    public function testIntegrationTypesCatalog(): void
    {
        $response = static::createClient()->request('GET', '/integration-types', [
            'headers' => $this->headers(self::MEMBER),
        ]);

        $this->assertResponseIsSuccessful();
        $types = array_column($response->toArray()['member'], null, 'id');
        $this->assertArrayHasKey('phrasea--expose', $types);
        $this->assertArrayHasKey('remove--bg', $types);
        $this->assertSame('remove.bg', $types['remove--bg']['name']);
        $this->assertTrue($types['remove--bg']['requiresWorkspace']);
        $this->assertContains('workflow', $types['remove--bg']['features']);
        $this->assertContains('asset-view', $types['tui--photo-editor']['features']);
        // The configuration reference documents the options
        $this->assertStringContainsString('apiKey', $types['remove--bg']['reference']);
        foreach ($types as $id => $type) {
            $this->assertStringNotContainsString('.', $id);
            $this->assertNotEmpty($type['displayName']);
        }

        // The configuration form is generated from the schema of the options
        $schema = $types['remove--bg']['schema'];
        $this->assertSame('object', $schema['type']);
        $this->assertTrue($schema['properties']['apiKey']['secret']);
        $this->assertSame('enabled', $schema['properties']['budgetLimit']['toggle']);

        static::createClient()->request('GET', '/integration-types/acme--unknown', [
            'headers' => $this->headers(self::MEMBER),
        ]);
        $this->assertResponseStatusCodeSame(404);
    }

    public function testIntegrationTypeSchemas(): void
    {
        $response = static::createClient()->request('GET', '/integration-types/core--face_recognition', [
            'headers' => $this->headers(self::MEMBER),
        ]);
        $this->assertResponseIsSuccessful();
        $properties = $response->toArray()['schema']['properties'];
        $this->assertSame('string', $properties['attribute']['type']);
        $this->assertSame('attribute', $properties['attribute']['widget']);
        $this->assertSame('entity', $properties['attribute']['widgetOptions']['type']);
        $this->assertTrue($properties['attribute']['widgetOptions']['multiple']);
        $this->assertTrue($properties['attribute']['required']);
        $this->assertSame('rendition', $properties['rendition']['widget']);
        $this->assertSame('float', $properties['minConfidence']['type']);
        $this->assertEquals(1, $properties['minConfidence']['max']);
        $this->assertSame('Min confidence', $properties['minConfidence']['label']);

        // One variant per analyzer, picked by its name
        $response = static::createClient()->request('GET', '/integration-types/core--file_analyzer', [
            'headers' => $this->headers(self::MEMBER),
        ]);
        $this->assertResponseIsSuccessful();
        $analyzers = $response->toArray()['schema']['properties']['analyzers'];
        $this->assertSame('list', $analyzers['type']);
        $this->assertSame('name', $analyzers['items']['discriminator']);
        $checksum = $analyzers['items']['variants']['checksum'];
        $this->assertSame('object', $checksum['type']);
        $this->assertTrue($checksum['properties']['name']['required']);
        $this->assertSame('enum', $checksum['properties']['max_severity']['type']);
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return list<string>
     */
    private function listIntegrationIds(string $userId, array $query = []): array
    {
        $response = static::createClient()->request('GET', '/integrations', [
            'headers' => $this->headers($userId),
            'query' => $query,
        ]);
        $this->assertResponseIsSuccessful();

        return array_column($response->toArray()['member'], 'id');
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return list<string>
     */
    private function listIntegrationTypes(string $userId, array $query = []): array
    {
        $response = static::createClient()->request('GET', '/integrations', [
            'headers' => $this->headers($userId),
            'query' => $query,
        ]);
        $this->assertResponseIsSuccessful();

        return array_column($response->toArray()['member'], 'integration');
    }

    /**
     * @return array<string, string>
     */
    private function clientHeaders(string $scope): array
    {
        return ['Authorization' => 'Bearer '.KeycloakClientTestMock::getClientCredentialJwt($scope)];
    }

    /**
     * The integrations listed to an OAuth client having the given scopes, by id.
     *
     * @param array<string, mixed> $query
     *
     * @return array<string, array<string, mixed>>
     */
    private function listIntegrationsAsClient(string $scope, array $query = []): array
    {
        $response = static::createClient()->request('GET', '/integrations', [
            'headers' => $this->clientHeaders($scope),
            'query' => $query,
        ]);
        $this->assertResponseIsSuccessful();

        return array_column($response->toArray()['member'], null, 'id');
    }

    private function findIntegration(string $id): ?WorkspaceIntegration
    {
        $em = self::getEntityManager();
        $em->clear();

        return $em->find(WorkspaceIntegration::class, $id);
    }
}
