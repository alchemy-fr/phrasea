<?php

declare(strict_types=1);

namespace App\Tests\Unit\Configurator\Vendor\RabbitMq;

use App\Configurator\Vendor\RabbitMq\ConsumerTimeouts;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ConsumerTimeoutsTest extends TestCase
{
    public function testDefaults(): void
    {
        $timeouts = new ConsumerTimeouts();

        $this->assertSame([
            '*' => 60,
            'p1' => 60,
            'p2' => 60,
            'bulk' => 3600,
            'heavy' => 14400,
            'bulk_heavy' => 14400,
            'heavy_low' => 14400,
            'bulk_heavy_low' => 14400,
            'task' => 86400,
        ], $timeouts->forApplication('databox'));
        $this->assertSame([
            '*' => 600,
            'p1' => 600,
        ], $timeouts->forApplication('expose'));
        $this->assertSame([
            '*' => 600,
            'p1' => 600,
            'p2' => 1800,
            'p3' => 3600,
        ], $timeouts->forApplication('uploader'));
    }

    public function testEmptyOverridesKeepDefaults(): void
    {
        $this->assertSame((new ConsumerTimeouts())->forApplication('databox'), (new ConsumerTimeouts("  \n "))->forApplication('databox'));
    }

    public function testOverrides(): void
    {
        $timeouts = new ConsumerTimeouts(' databox/heavy_low=28800  databox/p1=0 databox/*=7200 databox/new_queue=60 expose/p1=7200 ');

        $this->assertSame([
            '*' => 7200,
            'p2' => 60,
            'bulk' => 3600,
            'heavy' => 14400,
            'bulk_heavy' => 14400,
            'heavy_low' => 28800,
            'bulk_heavy_low' => 14400,
            'task' => 86400,
            'new_queue' => 60,
        ], $timeouts->forApplication('databox'));
        $this->assertSame([
            '*' => 600,
            'p1' => 7200,
        ], $timeouts->forApplication('expose'));
        $this->assertSame((new ConsumerTimeouts())->forApplication('uploader'), $timeouts->forApplication('uploader'));
    }

    public function testCatchAllCanBeRemoved(): void
    {
        $this->assertArrayNotHasKey('*', (new ConsumerTimeouts('uploader/*=0'))->forApplication('uploader'));
    }

    #[DataProvider('getInvalidOverrides')]
    public function testInvalidOverrideIsRefused(string $overrides): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage(ConsumerTimeouts::ENV_VAR);

        new ConsumerTimeouts($overrides);
    }

    public static function getInvalidOverrides(): array
    {
        return [
            'unknown application' => ['foo/p1=10'],
            'no value' => ['databox/heavy'],
            'not an integer' => ['databox/heavy=abc'],
            'negative' => ['databox/heavy=-5'],
            'decimal' => ['databox/heavy=1.5'],
            'no queue' => ['databox=10'],
            'empty queue' => ['databox/=10'],
            'valid entry then invalid one' => ['databox/p1=10 databox/p2'],
        ];
    }

    public function testUnknownApplicationIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new ConsumerTimeouts())->forApplication('foo');
    }

    public function testFromEnv(): void
    {
        $previous = getenv(ConsumerTimeouts::ENV_VAR);
        putenv(ConsumerTimeouts::ENV_VAR.'=expose/p1=60');
        try {
            $this->assertSame(['*' => 600, 'p1' => 60], ConsumerTimeouts::fromEnv()->forApplication('expose'));
        } finally {
            putenv(false === $previous ? ConsumerTimeouts::ENV_VAR : ConsumerTimeouts::ENV_VAR.'='.$previous);
        }
    }
}
