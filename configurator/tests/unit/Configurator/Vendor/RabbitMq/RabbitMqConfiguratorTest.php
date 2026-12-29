<?php

declare(strict_types=1);

namespace App\Tests\Unit\Configurator\Vendor\RabbitMq;

use App\Configurator\ConfigureContext;
use App\Configurator\Vendor\RabbitMq\RabbitMqConfigurator;
use App\Configurator\Vendor\RabbitMq\RabbitMqManager;
use App\Service\ServiceWaiter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;

final class RabbitMqConfiguratorTest extends TestCase
{
    private const string BASE_URI = 'http://rabbitmq/api/';

    private const array ENV = [
        'RABBITMQ_HOST' => null,
        'RABBITMQ_PORT' => null,
        'RABBITMQ_MANAGEMENT_URL' => null,
        'RABBITMQ_CONSOLE_URL' => null,
        'RABBITMQ_USER' => 'rabbit',
        'RABBITMQ_CONSUMER_TIMEOUTS' => null,
        'DATABOX_RABBITMQ_VHOST' => 'databox-vhost',
        'DATABOX_RABBITMQ_USER' => 'databox-user',
        'DATABOX_RABBITMQ_PASSWORD' => 'databox-pass',
        'EXPOSE_RABBITMQ_VHOST' => 'expose',
        'EXPOSE_RABBITMQ_USER' => 'expose-user',
        'EXPOSE_RABBITMQ_PASSWORD' => 'expose-pass',
        'UPLOADER_RABBITMQ_VHOST' => 'uploader',
        'UPLOADER_RABBITMQ_USER' => 'uploader-user',
        'UPLOADER_RABBITMQ_PASSWORD' => 'uploader-pass',
        'S3_EVENTS_RABBITMQ_USER' => 's3events-user',
        'S3_EVENTS_RABBITMQ_PASSWORD' => 's3events-pass',
    ];

    /**
     * @var array<string, string|false>
     */
    private array $previousEnv = [];

    /**
     * Policy requests made by the configurator, as "<method> <path>[ <body>]".
     *
     * @var list<string>
     */
    private array $policyCalls = [];

    /**
     * Policies returned by GET policies/<vhost>, per vhost.
     *
     * @var array<string, list<array<string, mixed>>>
     */
    private array $existingPolicies = [];

    private string $rabbitMqVersion = '3.13.7';

    /**
     * Requests other than the policy ones made by the configurator, as "<method> <path>".
     *
     * @var list<string>
     */
    private array $otherCalls = [];

    /**
     * Users created by the configurator, as "<name> <body>".
     *
     * @var list<string>
     */
    private array $userCalls = [];

    /**
     * Stands for RabbitMQ, whose ports the configurator waits for.
     *
     * @var resource
     */
    private $rabbitMqSocket;

    protected function setUp(): void
    {
        foreach (self::ENV as $name => $value) {
            $this->previousEnv[$name] = getenv($name);
            $this->setEnv($name, $value);
        }

        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $this->assertNotFalse($socket);
        $this->rabbitMqSocket = $socket;
        $address = stream_socket_get_name($socket, false);
        [$host, $port] = explode(':', $address);
        $this->setEnv('RABBITMQ_HOST', $host);
        $this->setEnv('RABBITMQ_PORT', $port);
        $this->setEnv('RABBITMQ_MANAGEMENT_URL', 'http://'.$address);
    }

    protected function tearDown(): void
    {
        fclose($this->rabbitMqSocket);
        foreach ($this->previousEnv as $name => $value) {
            $this->setEnv($name, false === $value ? null : $value);
        }
    }

    public function testDefaultPoliciesAreSetOnApplicationVhosts(): void
    {
        $this->createConfigurator()->configure(new NullOutput(), new ConfigureContext());

        $this->assertSame([
            'PUT policies/databox-vhost/phrasea-consumer-timeout {"pattern":".*","apply-to":"queues","definition":{"consumer-timeout":60000},"priority":0}',
            'PUT policies/databox-vhost/phrasea-consumer-timeout-p1 {"pattern":"^p1$","apply-to":"queues","definition":{"consumer-timeout":60000},"priority":1}',
            'PUT policies/databox-vhost/phrasea-consumer-timeout-p2 {"pattern":"^p2$","apply-to":"queues","definition":{"consumer-timeout":60000},"priority":1}',
            'PUT policies/databox-vhost/phrasea-consumer-timeout-bulk {"pattern":"^bulk$","apply-to":"queues","definition":{"consumer-timeout":3600000},"priority":1}',
            'PUT policies/databox-vhost/phrasea-consumer-timeout-heavy {"pattern":"^heavy$","apply-to":"queues","definition":{"consumer-timeout":14400000},"priority":1}',
            'PUT policies/databox-vhost/phrasea-consumer-timeout-bulk_heavy {"pattern":"^bulk_heavy$","apply-to":"queues","definition":{"consumer-timeout":14400000},"priority":1}',
            'PUT policies/databox-vhost/phrasea-consumer-timeout-heavy_low {"pattern":"^heavy_low$","apply-to":"queues","definition":{"consumer-timeout":14400000},"priority":1}',
            'PUT policies/databox-vhost/phrasea-consumer-timeout-bulk_heavy_low {"pattern":"^bulk_heavy_low$","apply-to":"queues","definition":{"consumer-timeout":14400000},"priority":1}',
            'PUT policies/databox-vhost/phrasea-consumer-timeout-task {"pattern":"^task$","apply-to":"queues","definition":{"consumer-timeout":86400000},"priority":1}',
            'GET policies/databox-vhost',
            'PUT policies/expose/phrasea-consumer-timeout {"pattern":".*","apply-to":"queues","definition":{"consumer-timeout":600000},"priority":0}',
            'PUT policies/expose/phrasea-consumer-timeout-p1 {"pattern":"^p1$","apply-to":"queues","definition":{"consumer-timeout":600000},"priority":1}',
            'GET policies/expose',
            'PUT policies/uploader/phrasea-consumer-timeout {"pattern":".*","apply-to":"queues","definition":{"consumer-timeout":600000},"priority":0}',
            'PUT policies/uploader/phrasea-consumer-timeout-p1 {"pattern":"^p1$","apply-to":"queues","definition":{"consumer-timeout":600000},"priority":1}',
            'PUT policies/uploader/phrasea-consumer-timeout-p2 {"pattern":"^p2$","apply-to":"queues","definition":{"consumer-timeout":1800000},"priority":1}',
            'PUT policies/uploader/phrasea-consumer-timeout-p3 {"pattern":"^p3$","apply-to":"queues","definition":{"consumer-timeout":3600000},"priority":1}',
            'GET policies/uploader',
        ], $this->policyCalls);
    }

    public function testPoliciesNoLongerWantedAreDeleted(): void
    {
        $this->setEnv('RABBITMQ_CONSUMER_TIMEOUTS', 'expose/p1=0 expose/new.queue=60');
        $this->existingPolicies['expose'] = [
            self::policy('phrasea-consumer-timeout'),
            self::policy('phrasea-consumer-timeout-p1'),
            self::policy('phrasea-consumer-timeout-old'),
            self::policy('phrasea-consumer-timeoutish'),
            self::policy('my-own-policy'),
        ];

        $this->createConfigurator()->configure(new NullOutput(), new ConfigureContext());

        $exposeCalls = array_values(array_filter($this->policyCalls, static fn (string $call): bool => str_contains($call, ' policies/expose')));
        $this->assertSame([
            'PUT policies/expose/phrasea-consumer-timeout {"pattern":".*","apply-to":"queues","definition":{"consumer-timeout":600000},"priority":0}',
            'PUT policies/expose/phrasea-consumer-timeout-new.queue {"pattern":"^new\\\\.queue$","apply-to":"queues","definition":{"consumer-timeout":60000},"priority":1}',
            'GET policies/expose',
            'DELETE policies/expose/phrasea-consumer-timeout-p1',
            'DELETE policies/expose/phrasea-consumer-timeout-old',
        ], $exposeCalls);
    }

    public function testConsumerTimeoutsAreSkippedOnVersionWithoutSupport(): void
    {
        $this->rabbitMqVersion = '3.11.28';
        $output = new BufferedOutput();

        $this->createConfigurator()->configure($output, new ConfigureContext());

        $this->assertSame([], $this->policyCalls);
        foreach (['databox-vhost', 'expose', 'uploader', RabbitMqConfigurator::S3_EVENTS_VHOST] as $vhost) {
            $this->assertContains('PUT vhosts/'.$vhost, $this->otherCalls);
        }
        $this->assertStringContainsString('RabbitMQ 3.11.28 does not accept "consumer-timeout" in a policy (3.12.0 or later required)', $output->fetch());
    }

    public function testConsumerTimeoutsAreSetFromFirstVersionWithSupport(): void
    {
        $this->rabbitMqVersion = RabbitMqConfigurator::CONSUMER_TIMEOUT_MIN_VERSION;

        $this->createConfigurator()->configure(new NullOutput(), new ConfigureContext());

        $this->assertNotSame([], $this->policyCalls);
    }

    public function testEachVhostGetsAUserOfItsOwn(): void
    {
        $this->createConfigurator()->configure(new NullOutput(), new ConfigureContext());

        $this->assertSame([
            'databox-user {"password":"databox-pass","tags":""}',
            'expose-user {"password":"expose-pass","tags":""}',
            'uploader-user {"password":"uploader-pass","tags":""}',
            's3events-user {"password":"s3events-pass","tags":""}',
        ], $this->userCalls);

        $permissions = array_values(array_filter($this->otherCalls, static fn (string $call): bool => str_starts_with($call, 'PUT permissions/')));
        $this->assertSame([
            'PUT permissions/databox-vhost/rabbit',
            'PUT permissions/databox-vhost/databox-user',
            'PUT permissions/expose/rabbit',
            'PUT permissions/expose/expose-user',
            'PUT permissions/uploader/rabbit',
            'PUT permissions/uploader/uploader-user',
            'PUT permissions/s3events/rabbit',
            'PUT permissions/s3events/s3events-user',
        ], $permissions);
    }

    public function testAnApplicationMayNotUseTheAdministrator(): void
    {
        $this->setEnv('EXPOSE_RABBITMQ_USER', 'rabbit');

        try {
            $this->createConfigurator()->configure(new NullOutput(), new ConfigureContext());
            $this->fail('The administrator was accepted as the user of an application.');
        } catch (\RuntimeException $e) {
            $this->assertSame('EXPOSE_RABBITMQ_USER is the RabbitMQ administrator (RABBITMQ_USER): give it a user of its own.', $e->getMessage());
        }

        $this->assertSame([], $this->userCalls);
        $this->assertSame([], $this->otherCalls);
    }

    public function testTwoVhostsMayNotShareAUser(): void
    {
        $this->setEnv('S3_EVENTS_RABBITMQ_USER', 'databox-user');

        try {
            $this->createConfigurator()->configure(new NullOutput(), new ConfigureContext());
            $this->fail('The same user was accepted for two vhosts.');
        } catch (\RuntimeException $e) {
            $this->assertSame('DATABOX_RABBITMQ_USER and S3_EVENTS_RABBITMQ_USER name the same RabbitMQ user: each vhost has a user of its own.', $e->getMessage());
        }

        $this->assertSame([], $this->userCalls);
    }

    #[DataProvider('provideRequiredAccountVariables')]
    public function testTheUserAndPasswordOfEachVhostAreRequired(string $variable): void
    {
        $this->setEnv($variable, '');

        try {
            $this->createConfigurator()->configure(new NullOutput(), new ConfigureContext());
            $this->fail(sprintf('An empty %s was accepted.', $variable));
        } catch (\RuntimeException $e) {
            $this->assertSame(sprintf('Environment variable %s is empty.', $variable), $e->getMessage());
        }

        $this->assertSame([], $this->userCalls);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function provideRequiredAccountVariables(): iterable
    {
        foreach (['DATABOX', 'EXPOSE', 'UPLOADER', 'S3_EVENTS'] as $prefix) {
            foreach (['USER', 'PASSWORD'] as $suffix) {
                $variable = sprintf('%s_RABBITMQ_%s', $prefix, $suffix);
                yield $variable => [$variable];
            }
        }
    }

    private function createConfigurator(): RabbitMqConfigurator
    {
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            $path = substr($url, strlen(self::BASE_URI));
            if ('overview' === $path) {
                return new MockResponse(json_encode(['rabbitmq_version' => $this->rabbitMqVersion]), [
                    'response_headers' => ['content-type' => 'application/json'],
                ]);
            }

            if ('PUT' === $method && str_starts_with($path, 'users/')) {
                $this->userCalls[] = sprintf('%s %s', substr($path, strlen('users/')), $options['body'] ?? '');

                return new MockResponse('', ['http_code' => 201]);
            }

            if (!str_starts_with($path, 'policies/')) {
                $this->otherCalls[] = sprintf('%s %s', $method, $path);

                return new MockResponse('', ['http_code' => 201]);
            }

            if ('GET' === $method) {
                $this->policyCalls[] = sprintf('%s %s', $method, $path);

                return new MockResponse(json_encode($this->existingPolicies[urldecode(substr($path, strlen('policies/')))] ?? []), [
                    'response_headers' => ['content-type' => 'application/json'],
                ]);
            }

            $this->policyCalls[] = rtrim(sprintf('%s %s %s', $method, $path, $options['body'] ?? ''));

            return new MockResponse('', ['http_code' => 'DELETE' === $method ? 204 : 201]);
        }, self::BASE_URI);

        return new RabbitMqConfigurator(
            new RabbitMqManager($client),
            ['databox', 'expose', 'uploader'],
            new ServiceWaiter(new MockHttpClient(static fn (): MockResponse => new MockResponse())),
        );
    }

    private static function policy(string $name): array
    {
        return ['vhost' => 'expose', 'name' => $name, 'pattern' => '.*', 'apply-to' => 'queues', 'definition' => [], 'priority' => 0];
    }

    private function setEnv(string $name, ?string $value): void
    {
        putenv(null === $value ? $name : $name.'='.$value);
    }
}
