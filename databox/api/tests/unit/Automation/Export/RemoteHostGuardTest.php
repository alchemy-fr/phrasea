<?php

declare(strict_types=1);

namespace App\Tests\Unit\Automation\Export;

use App\Automation\Export\RemoteHostGuard;
use App\Automation\Export\RemoteHostNotAllowedException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class RemoteHostGuardTest extends TestCase
{
    private const array DNS = [
        'files.example.com' => ['93.184.215.14', '2606:2800:21f:cb07:6820:80da:af6b:8b2c'],
        'db.internal' => ['10.0.0.12'],
        'rebound.example.com' => ['93.184.215.14', '127.0.0.1'],
        'ipv6-only.internal' => ['fd12:3456:789a::1'],
    ];

    /**
     * @var string[]
     */
    private array $lookups = [];

    #[DataProvider('getPrivateHosts')]
    public function testAHostOfThePrivateNetworkIsRefused(string $host): void
    {
        $this->expectException(RemoteHostNotAllowedException::class);
        $this->expectExceptionMessage('is unknown or belongs to a private network');

        $this->createGuard()->resolve($host);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function getPrivateHosts(): iterable
    {
        yield 'loopback' => ['127.0.0.1'];
        yield 'loopback, IPv6' => ['::1'];
        yield 'loopback, bracketed IPv6' => ['[::1]'];
        yield 'private range' => ['10.1.2.3'];
        yield 'metadata endpoint' => ['169.254.169.254'];
        yield 'unspecified' => ['0.0.0.0'];
        yield 'IPv4-mapped' => ['::ffff:10.0.0.1'];
        yield 'unique local' => ['fd00::1'];
        yield 'private name' => ['db.internal'];
        yield 'private name, other case' => ['DB.Internal.'];
        yield 'IPv6 only private name' => ['ipv6-only.internal'];
        yield 'one private address among public ones' => ['rebound.example.com'];
        yield 'unknown name' => ['nowhere.example.com'];
    }

    public function testAPublicHostIsReachedAtTheAddressThatWasChecked(): void
    {
        $guard = $this->createGuard();

        $this->assertSame('93.184.215.14', $guard->resolve('files.example.com'));
        $this->assertSame('8.8.8.8', $guard->resolve('8.8.8.8'));
        $this->assertSame('2606:2800:21f:cb07:6820:80da:af6b:8b2c', $guard->resolve('[2606:2800:21f:cb07:6820:80da:af6b:8b2c]'));
        $this->assertSame(['files.example.com'], $this->lookups);
    }

    public function testAListedHostIsReachedByItsName(): void
    {
        $guard = $this->createGuard(privateHosts: ' DB.internal , 10.1.2.3,,[::1]');

        $this->assertSame('db.internal', $guard->resolve('db.internal.'));
        $this->assertSame('10.1.2.3', $guard->resolve('10.1.2.3'));
        $this->assertSame('::1', $guard->resolve('[::1]'));
        $this->assertSame([], $this->lookups);

        $this->expectException(RemoteHostNotAllowedException::class);
        $guard->resolve('10.1.2.4');
    }

    public function testAnyHostIsReachedInTheDevEnvironment(): void
    {
        $guard = $this->createGuard('dev');

        $this->assertSame('db.internal', $guard->resolve('db.internal'));
        $this->assertSame('127.0.0.1', $guard->resolve('127.0.0.1'));
        $this->assertSame([], $this->lookups);
    }

    private function createGuard(string $env = 'prod', ?string $privateHosts = null): RemoteHostGuard
    {
        return new RemoteHostGuard($env, $privateHosts, function (string $host): array {
            $this->lookups[] = $host;

            return self::DNS[$host] ?? [];
        });
    }
}
