<?php

declare(strict_types=1);

namespace App\Tests\Functional\Integration\Expose;

use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use App\Entity\Integration\IntegrationData;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Phrasea\Expose\ExposeIntegration;
use App\Tests\Functional\AbstractDataboxTestCase;
use Ramsey\Uuid\Uuid;
use Symfony\Contracts\HttpClient\ResponseInterface;

final class ExposeIntegrationControllerTest extends AbstractDataboxTestCase
{
    use ExposeTestTrait;

    private const string OWNER = KeycloakClientTestMock::USER_UID;
    private const string MEMBER = KeycloakClientTestMock::OTHER_USER_UID;
    private const string ACCESS_TOKEN_REFUSED = 'Expose refused the access token of the OAuth client "expose-app"';

    private FakeExposeApi $api;
    private WorkspaceIntegration $integration;

    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new FakeExposeApi();
        $this->integration = $this->createExposeIntegration(null, self::OWNER);
        ExposeHttpClientMock::$api = $this->api;
    }

    protected function tearDown(): void
    {
        ExposeHttpClientMock::$api = null;
        parent::tearDown();
    }

    /**
     * @param array<string, mixed> $json
     */
    private function createPublication(string $userId, array $json): ResponseInterface
    {
        return static::createClient()->request('POST', '/integrations/expose/'.$this->integration->getId().'/publications', [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor($userId),
            ],
            'json' => $json,
        ]);
    }

    /**
     * @param array<string, mixed> $json
     */
    private function runSync(string $userId, array $json): ResponseInterface
    {
        return $this->runAction('sync', $userId, $json);
    }

    /**
     * @param array<string, mixed> $json
     */
    private function runAction(string $action, string $userId, array $json): ResponseInterface
    {
        return static::createClient()->request('POST', '/integrations/'.$this->integration->getId().'/actions/'.$action, [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor($userId),
            ],
            'json' => $json,
        ]);
    }

    private function proxyPublications(string $userId): ResponseInterface
    {
        return static::createClient()->request('GET', '/integrations/expose/'.$this->integration->getId().'/proxy/publications', [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor($userId),
            ],
        ]);
    }

    /**
     * The message the client shows.
     */
    private static function getErrorMessage(ResponseInterface $response): string
    {
        $data = $response->toArray(false);

        return (string) ($data['detail'] ?? $data['description'] ?? $data['message'] ?? '');
    }

    public function testCreatesAPublicationFromTheAllowedProperties(): void
    {
        $this->createExposeToken($this->integration, self::OWNER);

        $response = $this->createPublication(self::OWNER, [
            'title' => ' Press kit ',
            'slug' => 'press-kit',
            'description' => '',
            'enabled' => false,
            'parent' => 'parent-id',
            'profile' => '/publication-profiles/profile-id',
            'ownerId' => 'someone-else',
            'config' => ['securityMethod' => 'none'],
        ]);

        $this->assertSame(201, $response->getStatusCode(), $response->getContent(false));
        $data = $response->toArray();
        $this->assertSame('Press kit', $data['title']);
        $this->assertSame([
            'title' => 'Press kit',
            'slug' => 'press-kit',
            'config' => ['enabled' => false],
            'parent' => '/publications/parent-id',
            'profile' => '/publication-profiles/profile-id',
        ], $this->api->publications[$data['id']]['data']);
    }

    public function testTheSyncOfABasketCreatesThePublicationFromItsProperties(): void
    {
        $this->createExposeToken($this->integration, self::OWNER);
        $basket = $this->createBasket(['ownerId' => self::OWNER, 'name' => 'Basket']);

        $response = $this->runSync(self::OWNER, [
            'basketId' => $basket->getId(),
            'ignoreRoi' => true,
            'publication' => [
                'title' => 'Basket',
                'enabled' => true,
                'profile' => 'profile-id',
            ],
        ]);

        $this->assertSame(201, $response->getStatusCode(), $response->getContent(false));
        $this->assertCount(1, $this->api->publications);
        $publication = array_values($this->api->publications)[0];
        $this->assertSame([
            'title' => 'Basket',
            'config' => ['enabled' => true],
            'profile' => '/publication-profiles/profile-id',
        ], $publication['data']);

        $value = $response->toArray()['value'];
        $this->assertSame(array_key_first($this->api->publications), $value['id']);
        $this->assertSame('Basket', $value['title']);
        $this->assertTrue($value['ignoreRoi']);
    }

    public function testTheSyncOfABasketStoresTheAdditionalRenditions(): void
    {
        $workspace = $this->createWorkspace(['ownerId' => self::OWNER]);
        $this->integration = $this->createExposeIntegration($workspace, self::OWNER);
        $this->createExposeToken($this->integration, self::OWNER);
        $basket = $this->createBasket(['ownerId' => self::OWNER, 'name' => 'Basket']);
        $web = $this->createExposeRenditionDefinition($workspace, 'web', public: true);
        $print = $this->createExposeRenditionDefinition($workspace, 'print');
        $sync = fn (array $renditions): ResponseInterface => $this->runSync(self::OWNER, [
            'basketId' => $basket->getId(),
            'publication' => ['title' => 'Basket'],
            'renditions' => $renditions,
        ]);

        // A private rendition requires the share permission on its policy
        $response = $sync([$web->getId(), $print->getId()]);
        $this->assertSame(403, $response->getStatusCode(), $response->getContent(false));
        $this->assertSame([], $this->api->publications);

        $otherWorkspace = $this->createWorkspace(['ownerId' => self::OWNER, 'slug' => 'other-workspace']);
        $foreign = $this->createExposeRenditionDefinition($otherWorkspace, 'foreign', public: true);
        $response = $sync([$foreign->getId()]);
        $this->assertSame(400, $response->getStatusCode(), $response->getContent(false));
        $response = $sync([Uuid::uuid4()->toString()]);
        $this->assertSame(400, $response->getStatusCode(), $response->getContent(false));
        $response = $sync(['not-an-id']);
        $this->assertSame(400, $response->getStatusCode(), $response->getContent(false));
        $this->assertSame([], $this->api->publications);

        $this->grantUserOnObject(self::OWNER, $print->getPolicy(), PermissionInterface::VIEW | PermissionInterface::CHILD_SHARE);
        $response = $sync([$print->getId(), $web->getId(), $print->getId()]);

        $this->assertSame(201, $response->getStatusCode(), $response->getContent(false));
        $this->assertSame([
            ['id' => $print->getId(), 'name' => 'print'],
            ['id' => $web->getId(), 'name' => 'web'],
        ], $response->toArray()['value']['renditions']);
        // The response transformed the stored value
        $em = self::getEntityManager();
        $em->clear();
        $data = $em->find(IntegrationData::class, $response->toArray()['id']);
        $this->assertSame([$print->getId(), $web->getId()], ExposeIntegration::readPublicationData($data)['renditions']);
    }

    public function testTheSyncOfABasketRequiresATitle(): void
    {
        $this->createExposeToken($this->integration, self::OWNER);
        $basket = $this->createBasket(['ownerId' => self::OWNER]);

        $response = $this->runSync(self::OWNER, [
            'basketId' => $basket->getId(),
            'publication' => ['title' => ''],
        ]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('The title is required', self::getErrorMessage($response));
        $this->assertSame([], $this->api->publications);
    }

    public function testTheSyncOfABasketExplainsTheRefusalToCreateThePublication(): void
    {
        $this->createExposeToken($this->integration, self::OWNER);
        $basket = $this->createBasket(['ownerId' => self::OWNER]);
        $this->api->failures['POST /publications'] = 403;

        $response = $this->runSync(self::OWNER, [
            'basketId' => $basket->getId(),
            'publication' => ['title' => 'Basket'],
        ]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(
            'Expose refused to create the publication: your Expose account is not allowed to create publications. Ask an Expose administrator to grant you this permission.',
            self::getErrorMessage($response),
        );
        $this->assertSame([], $this->api->publications);
        $this->assertSame([], self::getEntityManager()->getRepository(IntegrationData::class)->findBy(['integration' => $this->integration->getId()]));
    }

    public function testExplainsTheRefusalToCreateAPublicationInAParentWithAProfile(): void
    {
        $this->createExposeToken($this->integration, self::OWNER);
        $this->api->failures['POST /publications'] = 403;

        $response = $this->createPublication(self::OWNER, [
            'title' => 'Press kit',
            'parent' => '/publications/parent-id',
            'profile' => 'profile-id',
        ]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(
            'Expose refused to create the publication: your Expose account is not allowed to create publications, to add a publication to the publication "parent-id" (which requires the right to edit it) or to use the publication profile "profile-id". Ask an Expose administrator to grant you this permission.',
            self::getErrorMessage($response),
        );
    }

    public function testTheSyncOfABasketRequiresAnAuthorizedIntegration(): void
    {
        $basket = $this->createBasket(['ownerId' => self::OWNER]);

        $response = $this->runSync(self::OWNER, [
            'basketId' => $basket->getId(),
            'publication' => ['title' => 'Basket'],
        ]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(ExposeIntegration::MISSING_TOKEN_MESSAGE, self::getErrorMessage($response));
        $this->assertSame([], $this->api->requests);
    }

    public function testDeletingThePublicationOfABasketRequiresAnAuthorizedIntegration(): void
    {
        $response = $this->runAction('stop', self::OWNER, [
            'id' => Uuid::uuid4()->toString(),
            'deletePublication' => true,
        ]);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame(ExposeIntegration::MISSING_TOKEN_MESSAGE, self::getErrorMessage($response));
        $this->assertSame([], $this->api->requests);
    }

    public function testRequiresATitle(): void
    {
        $this->createExposeToken($this->integration, self::OWNER);

        $this->assertSame(400, $this->createPublication(self::OWNER, ['title' => ' '])->getStatusCode());
        $this->assertSame([], $this->api->publications);
    }

    public function testReportsTheRefusalOfExpose(): void
    {
        $this->createExposeToken($this->integration, self::OWNER);
        $this->api->failures['POST /publications'] = 422;

        $response = $this->createPublication(self::OWNER, ['title' => 'Press kit']);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString('Failure', $response->getContent(false));
    }

    public function testExplainsTheRefusalOfTheAccessToken(): void
    {
        $this->createExposeToken($this->integration, self::OWNER);
        $this->api->failures['POST /publications'] = 401;

        $response = $this->createPublication(self::OWNER, ['title' => 'Press kit']);

        $this->assertSame(400, $response->getStatusCode());
        $message = self::getErrorMessage($response);
        $this->assertStringContainsString(self::ACCESS_TOKEN_REFUSED, $message);
        $this->assertStringContainsString('the client must have the "expose-api" client scope', $message);
    }

    public function testTheProxiesExplainTheRefusalOfTheAccessToken(): void
    {
        $this->createExposeToken($this->integration, self::OWNER);
        $this->api->failures['GET /publications'] = 401;

        $response = $this->proxyPublications(self::OWNER);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertStringContainsString(self::ACCESS_TOKEN_REFUSED, self::getErrorMessage($response));
    }

    public function testTheProxiesReportTheRefusalOfExpose(): void
    {
        $this->createExposeToken($this->integration, self::OWNER);
        $this->api->failures['GET /publications'] = 403;

        $response = $this->proxyPublications(self::OWNER);

        $this->assertSame(400, $response->getStatusCode());
        $this->assertSame('Failure', self::getErrorMessage($response));
    }

    public function testTheProxiesRequireAnAuthorizedIntegration(): void
    {
        $this->assertSame(403, $this->proxyPublications(self::OWNER)->getStatusCode());
        $this->assertSame([], $this->api->requests);
    }

    public function testRequiresTheRightToInteract(): void
    {
        $this->createExposeToken($this->integration, self::MEMBER);

        $this->assertSame(403, $this->createPublication(self::MEMBER, ['title' => 'Press kit'])->getStatusCode());

        $this->grantUserOnObject(self::MEMBER, $this->integration, PermissionInterface::CHILD_EDIT);
        $this->assertSame(201, $this->createPublication(self::MEMBER, ['title' => 'Press kit'])->getStatusCode());
    }

    public function testRequiresAnAuthorizedIntegration(): void
    {
        $this->assertSame(403, $this->createPublication(self::OWNER, ['title' => 'Press kit'])->getStatusCode());
        $this->assertSame([], $this->api->publications);
    }
}
