<?php

declare(strict_types=1);

namespace App\Tests\Unit\Security;

use Alchemy\AuthBundle\Client\KeycloakClient;
use Alchemy\AuthBundle\Client\KeycloakUrlGenerator;
use Alchemy\AuthBundle\Client\ServiceAccountClient;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\JsonMockResponse;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * The token of the service account is cached: when Keycloak refuses it, it is asked again once.
 */
final class ServiceAccountClientTest extends TestCase
{
    private const string TOKEN_CACHE_KEY = 'admin_access_token';
    private const array ALICE = ['id' => 'alice-id', 'username' => 'alice'];

    private ArrayAdapter $cache;
    private int $tokenRequests = 0;

    /**
     * The token sent with each request to the admin API.
     *
     * @var list<string>
     */
    private array $adminRequests = [];

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
        $this->cache->save($this->cache->getItem(self::TOKEN_CACHE_KEY)->set('stale-token'));
    }

    /**
     * @param class-string<\Throwable> $refusal the exception KeycloakClient makes of the refusal
     */
    #[DataProvider('getRefusals')]
    public function testARefusedTokenIsRenewedOnce(int $statusCode, string $refusal): void
    {
        [$serviceAccount, $keycloak] = $this->createClients(static fn (string $token): int => 'stale-token' === $token ? $statusCode : 200);

        $refused = [];
        $users = $serviceAccount->executeWithAccessToken(function (string $token) use ($keycloak, &$refused): array {
            try {
                return $keycloak->getUsersByIds($token, ['alice-id']);
            } catch (\Throwable $e) {
                $refused[] = $e::class;

                throw $e;
            }
        });

        $this->assertSame(['alice-id' => self::ALICE], $users);
        $this->assertSame([$refusal], $refused);
        $this->assertSame(1, $this->tokenRequests);
        $this->assertSame(['stale-token', 'fresh-token'], $this->adminRequests);
        $this->assertSame('fresh-token', $this->cache->getItem(self::TOKEN_CACHE_KEY)->get());
    }

    /**
     * @return iterable<string, array{int, class-string<\Throwable>}>
     */
    public static function getRefusals(): iterable
    {
        yield 'unauthorized' => [401, HttpException::class];
        yield 'forbidden' => [403, AccessDeniedHttpException::class];
    }

    public function testATokenStillRefusedAfterItsRenewalIsAnError(): void
    {
        [$serviceAccount, $keycloak] = $this->createClients(static fn (): int => 401);

        try {
            $serviceAccount->executeWithAccessToken(fn (string $token): array => $keycloak->getUsersByIds($token, ['alice-id']));
            $this->fail('The refusal of Keycloak was expected to go through');
        } catch (HttpException $e) {
            $this->assertSame(401, $e->getStatusCode());
        }

        $this->assertSame(1, $this->tokenRequests);
        $this->assertSame(['stale-token', 'fresh-token'], $this->adminRequests);
    }

    public function testAServerErrorDoesNotRenewTheToken(): void
    {
        [$serviceAccount, $keycloak] = $this->createClients(static fn (): int => 500);

        try {
            $serviceAccount->executeWithAccessToken(fn (string $token): array => $keycloak->getUsersByIds($token, ['alice-id']));
            $this->fail('The error of Keycloak was expected to go through');
        } catch (HttpException $e) {
            $this->assertSame(500, $e->getStatusCode());
        }

        $this->assertSame(0, $this->tokenRequests);
        $this->assertSame(['stale-token'], $this->adminRequests);
        $this->assertSame('stale-token', $this->cache->getItem(self::TOKEN_CACHE_KEY)->get());
    }

    /**
     * @param callable(string): int $adminStatusCode the answer of the admin API to a token
     *
     * @return array{ServiceAccountClient, KeycloakClient}
     */
    private function createClients(callable $adminStatusCode): array
    {
        $http = new MockHttpClient(function (string $method, string $url, array $options) use ($adminStatusCode): ResponseInterface {
            if (str_ends_with($url, '/protocol/openid-connect/token')) {
                ++$this->tokenRequests;

                return new JsonMockResponse(['access_token' => 'fresh-token', 'expires_in' => 300]);
            }

            $this->assertStringContainsString('/admin/realms/phrasea/users', $url);
            $token = substr($options['normalized_headers']['authorization'][0], strlen('Authorization: Bearer '));
            $this->adminRequests[] = $token;

            $statusCode = $adminStatusCode($token);

            return new JsonMockResponse(200 === $statusCode ? [self::ALICE] : ['error' => 'HTTP '.$statusCode], ['http_code' => $statusCode]);
        });

        $keycloak = new KeycloakClient(
            $http,
            new KeycloakUrlGenerator('https://keycloak.test', null, 'phrasea'),
            $this->cache,
            'databox-admin',
            'secret',
        );

        return [new ServiceAccountClient($keycloak, $this->cache), $keycloak];
    }
}
