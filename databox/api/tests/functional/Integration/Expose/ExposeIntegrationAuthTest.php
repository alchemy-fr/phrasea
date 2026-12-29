<?php

declare(strict_types=1);

namespace App\Tests\Functional\Integration\Expose;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use ApiPlatform\Test\Client;
use App\Entity\Integration\IntegrationToken;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Core\Watermark\WatermarkIntegration;
use App\Tests\Functional\AbstractDataboxTestCase;
use Symfony\Component\BrowserKit\Cookie;

/**
 * The popup that authorizes an Expose integration: /auth redirects to Expose, which redirects
 * back to /code with the code to exchange for the tokens of the user.
 */
final class ExposeIntegrationAuthTest extends AbstractDataboxTestCase
{
    use ExposeTestTrait;

    private const string OWNER = KeycloakClientTestMock::USER_UID;

    private FakeExposeApi $api;
    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->api = new FakeExposeApi();
        ExposeHttpClientMock::$api = $this->api;
        $this->client = static::createClient();
        // The one-time tokens live in a cache pool of the kernel
        $this->client->disableReboot();
    }

    protected function tearDown(): void
    {
        ExposeHttpClientMock::$api = null;
        parent::tearDown();
    }

    private function createOneTimeToken(string $userId): string
    {
        return (string) $this->client->request('POST', '/ott', [
            'headers' => ['Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor($userId)],
            'json' => [],
        ])->toArray()['token'];
    }

    /**
     * @return list<IntegrationToken>
     */
    private function findTokens(WorkspaceIntegration $integration): array
    {
        $em = self::getEntityManager();
        $em->clear();

        return $em->getRepository(IntegrationToken::class)->findBy(['integration' => $integration->getId()]);
    }

    /**
     * Asks for the authorization as the popup of the client does.
     *
     * @return string the state sent to Expose
     */
    private function authorize(WorkspaceIntegration $integration, string $userId): string
    {
        $response = $this->client->request('GET', '/integrations/'.$integration->getId().'/auth?token='.$this->createOneTimeToken($userId));
        $this->assertResponseStatusCodeSame(302);
        $location = $response->getHeaders(false)['location'][0];
        $this->assertStringStartsWith(FakeExposeApi::BASE_URL.'/oauth/v2/authorize?client_id=expose-app&', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);

        return (string) $query['state'];
    }

    public function testTheCodeIsExchangedForTheTokensOfTheUser(): void
    {
        $integration = $this->createExposeIntegration(null, self::OWNER);
        $state = $this->authorize($integration, self::OWNER);

        $this->client->request('GET', '/integrations/'.$integration->getId().'/code?code=the-code&state='.$state);
        $this->assertResponseIsSuccessful();

        $this->assertSame(['POST /oauth/v2/token'], $this->api->requests);
        $this->assertSame('authorization_code', $this->api->tokenRequest['grant_type']);
        $this->assertSame('the-code', $this->api->tokenRequest['code']);
        $this->assertSame('expose-app', $this->api->tokenRequest['client_id']);
        $this->assertStringEndsWith('/integrations/'.$integration->getId().'/code', $this->api->tokenRequest['redirect_uri']);

        $tokens = $this->findTokens($integration);
        $this->assertCount(1, $tokens);
        $this->assertSame(self::OWNER, $tokens[0]->getUserId());

        // Once only
        $this->client->request('GET', '/integrations/'.$integration->getId().'/code?code=the-code&state='.$state);
        $this->assertResponseStatusCodeSame(403);
        $this->assertCount(1, $this->findTokens($integration));
    }

    public function testTheStateSentToTheIntegrationIsNotTheOneTimeToken(): void
    {
        $integration = $this->createExposeIntegration(null, self::OWNER);
        $token = $this->createOneTimeToken(self::OWNER);

        $response = $this->client->request('GET', '/integrations/'.$integration->getId().'/auth?token='.$token);
        $this->assertResponseStatusCodeSame(302);
        $this->assertStringNotContainsString($token, $response->getHeaders(false)['location'][0]);

        // The one-time token is consumed: it neither authorizes again nor stands for a state
        $this->client->request('GET', '/integrations/'.$integration->getId().'/code?code=the-code&state='.$token);
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/integrations/'.$integration->getId().'/auth?token='.$token);
        $this->assertResponseStatusCodeSame(401);
        $this->assertSame([], $this->api->requests);
    }

    public function testAStateIsOnlyWorthForItsIntegration(): void
    {
        $integration = $this->createExposeIntegration(null, self::OWNER);
        $other = $this->createExposeIntegration(null, self::OWNER);
        $state = $this->authorize($other, self::OWNER);
        // The secret of the browser, made for the other integration, sent along anyway
        $nonce = $this->client->getCookieJar()->get('integration_auth_state', '/integrations/'.$other->getId().'/code')?->getValue();
        $this->assertNotNull($nonce);
        $this->client->getCookieJar()->set(new Cookie('integration_auth_state', $nonce, null, '/integrations/'.$integration->getId().'/code'));

        $this->client->request('GET', '/integrations/'.$integration->getId().'/code?code=the-code&state='.$state);
        $this->assertResponseStatusCodeSame(403);

        $this->assertSame([], $this->api->requests);
        $this->assertCount(0, $this->findTokens($integration));
        $this->assertCount(0, $this->findTokens($other));
    }

    public function testAStateIsOnlyWorthInTheBrowserThatAskedForIt(): void
    {
        $integration = $this->createExposeIntegration(null, self::OWNER);
        $state = $this->authorize($integration, self::OWNER);
        $this->client->getCookieJar()->clear();

        $this->client->request('GET', '/integrations/'.$integration->getId().'/code?code=the-code&state='.$state);
        $this->assertResponseStatusCodeSame(403);

        $this->assertSame([], $this->api->requests);
        $this->assertCount(0, $this->findTokens($integration));
    }

    public function testAnIntegrationIsAuthorizedByWhoReadsItsWorkspace(): void
    {
        $workspace = $this->createWorkspace(['name' => 'Private', 'slug' => 'private', 'ownerId' => self::OWNER]);
        $integration = $this->createExposeIntegration($workspace, self::OWNER);

        $this->client->request('GET', '/integrations/'.$integration->getId().'/auth?token='.$this->createOneTimeToken(KeycloakClientTestMock::OTHER_USER_UID));
        $this->assertResponseStatusCodeSame(403);

        $this->authorize($integration, self::OWNER);
    }

    public function testNothingIsAskedToTheIntegrationWithoutAValidState(): void
    {
        $integration = $this->createExposeIntegration(null, self::OWNER);

        $this->client->request('GET', '/integrations/'.$integration->getId().'/code?code=the-code&state=unknown');
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/integrations/'.$integration->getId().'/code?code=the-code&state='.str_repeat('a', 64));
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/integrations/'.$integration->getId().'/code?code=the-code');
        $this->assertResponseStatusCodeSame(403);
        $this->client->request('GET', '/integrations/'.$integration->getId().'/code?state='.str_repeat('a', 64));
        $this->assertResponseStatusCodeSame(400);

        $this->assertSame([], $this->api->requests);
        $this->assertCount(0, $this->findTokens($integration));
    }

    public function testACodeRefusedByExposeGivesNoToken(): void
    {
        $integration = $this->createExposeIntegration(null, self::OWNER);
        $state = $this->authorize($integration, self::OWNER);
        $this->api->failures['POST /oauth/v2/token'] = 400;

        $this->client->request('GET', '/integrations/'.$integration->getId().'/code?code=the-code&state='.$state);
        $this->assertResponseStatusCodeSame(400);
        $this->assertCount(0, $this->findTokens($integration));
    }

    public function testOnlyAnExposeIntegrationIsAuthorized(): void
    {
        $em = self::getEntityManager();
        $integration = new WorkspaceIntegration();
        $integration->setWorkspace($this->getOrCreateDefaultWorkspace());
        $integration->setIntegration(WatermarkIntegration::getName());
        $integration->setConfig(['baseUrl' => FakeExposeApi::BASE_URL, 'clientId' => 'expose-app']);
        $integration->setOwnerId(self::OWNER);
        $integration->setPublic(false);
        $integration->setEnabled(true);
        $em->persist($integration);
        $em->flush();
        $token = $this->createOneTimeToken(self::OWNER);

        $this->client->request('GET', '/integrations/'.$integration->getId().'/auth?token='.$token);
        $this->assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/integrations/'.$integration->getId().'/code?code=the-code&state='.$token);
        $this->assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/integrations/7f0c1a0e-6f0f-4f0c-9a52-3f1d5d6f0a11/code?code=the-code&state='.$token);
        $this->assertResponseStatusCodeSame(404);

        $this->assertSame([], $this->api->requests);
    }
}
