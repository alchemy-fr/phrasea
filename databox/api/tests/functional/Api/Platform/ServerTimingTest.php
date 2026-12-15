<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Platform;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use App\Tests\Functional\AbstractSearchTestCase;
use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Server-Timing header, enabled with the SQL queries by phpunit.xml.dist
 * (SERVER_TIMING_ENABLED, SERVER_TIMING_DB_ENABLED).
 */
final class ServerTimingTest extends AbstractSearchTestCase
{
    private const string DB_METRIC = '/\bdb;dur=[\d.]+;desc="(\d+) queries"/';

    public function testTheSqlQueriesOfTheRequestAreTimed(): void
    {
        self::enableFixtures();
        $response = static::createClient()->request('GET', '/assets?limit=10', [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::USER_UID),
            ],
        ]);

        $this->assertResponseIsSuccessful();
        $header = $this->getServerTiming($response);
        $this->assertStringContainsString('app;dur=', $header);
        $this->assertStringContainsString('es;dur=', $header);
        $this->assertMatchesRegularExpression(self::DB_METRIC, $header);
        preg_match(self::DB_METRIC, $header, $matches);
        $this->assertGreaterThan(0, (int) $matches[1]);
    }

    public function testARequestWithoutSqlHasNoDbTiming(): void
    {
        $response = static::createClient()->request('GET', '/_health/version');

        $this->assertResponseIsSuccessful();
        $header = $this->getServerTiming($response);
        $this->assertStringContainsString('app;dur=', $header);
        $this->assertStringNotContainsString('db;dur=', $header);
    }

    private function getServerTiming(ResponseInterface $response): string
    {
        $header = $response->getHeaders(false)['server-timing'][0] ?? null;
        $this->assertNotNull($header, 'The response has no Server-Timing header');

        return $header;
    }
}
