<?php

declare(strict_types=1);

namespace App\Tests\Unit\Configurator\Vendor\RabbitMq;

use App\Configurator\Vendor\RabbitMq\RabbitMqManager;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;

final class RabbitMqManagerTest extends TestCase
{
    private const string BASE_URI = 'http://rabbitmq:15672/api/';

    public function testGetVersion(): void
    {
        $response = new MockResponse('{"management_version":"4.1.0","rabbitmq_version":"4.1.0"}', [
            'response_headers' => ['content-type' => 'application/json'],
        ]);
        $manager = new RabbitMqManager(new MockHttpClient($response, self::BASE_URI));

        $this->assertSame('4.1.0', $manager->getVersion());
        $this->assertSame(self::BASE_URI.'overview', $response->getRequestUrl());
    }

    public function testSetPolicy(): void
    {
        $response = new MockResponse('', ['http_code' => 201]);
        $manager = new RabbitMqManager(new MockHttpClient($response, self::BASE_URI));

        $manager->setPolicy('data/box', 'phrasea-consumer-timeout-heavy', '^heavy$', ['consumer-timeout' => 14400000], 1);

        $this->assertSame('PUT', $response->getRequestMethod());
        $this->assertSame(self::BASE_URI.'policies/data%2Fbox/phrasea-consumer-timeout-heavy', $response->getRequestUrl());
        $this->assertSame(
            '{"pattern":"^heavy$","apply-to":"queues","definition":{"consumer-timeout":14400000},"priority":1}',
            $response->getRequestOptions()['body'],
        );
    }

    public function testListPolicies(): void
    {
        $policies = [
            ['vhost' => 'databox', 'name' => 'phrasea-consumer-timeout', 'pattern' => '.*', 'apply-to' => 'queues', 'definition' => ['consumer-timeout' => 14400000], 'priority' => 0],
        ];
        $response = new MockResponse(json_encode($policies), ['response_headers' => ['content-type' => 'application/json']]);
        $manager = new RabbitMqManager(new MockHttpClient($response, self::BASE_URI));

        $this->assertSame($policies, $manager->listPolicies('databox'));
        $this->assertSame('GET', $response->getRequestMethod());
        $this->assertSame(self::BASE_URI.'policies/databox', $response->getRequestUrl());
    }

    public function testDeletePolicy(): void
    {
        $response = new MockResponse('', ['http_code' => 204]);
        $manager = new RabbitMqManager(new MockHttpClient($response, self::BASE_URI));

        $manager->deletePolicy('databox', 'phrasea-consumer-timeout-old');

        $this->assertSame('DELETE', $response->getRequestMethod());
        $this->assertSame(self::BASE_URI.'policies/databox/phrasea-consumer-timeout-old', $response->getRequestUrl());
    }

    public function testDeleteMissingPolicyIsTolerated(): void
    {
        $manager = new RabbitMqManager(new MockHttpClient(new MockResponse('{"error":"Object Not Found"}', ['http_code' => 404]), self::BASE_URI));

        $manager->deletePolicy('databox', 'phrasea-consumer-timeout-old');

        $this->addToAssertionCount(1);
    }

    public function testDeletePolicyFailureIsReported(): void
    {
        $manager = new RabbitMqManager(new MockHttpClient(new MockResponse('', ['http_code' => 401]), self::BASE_URI));

        $this->expectException(HttpExceptionInterface::class);

        $manager->deletePolicy('databox', 'phrasea-consumer-timeout-old');
    }
}
