<?php

declare(strict_types=1);

namespace Alchemy\AdminBundle\Tests;

use Alchemy\AdminBundle\Filter\IpAddressFilter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class IpAddressFilterTest extends TestCase
{
    #[DataProvider('getIpCases')]
    public function testIsIp(bool $expected, string $value): void
    {
        $this->assertSame($expected, IpAddressFilter::isIp($value));
    }

    public static function getIpCases(): array
    {
        return [
            [true, '192.0.2.10'],
            [true, '10.230.0.1'],
            [true, '::1'],
            [true, '2001:db8::7'],
            [true, '::ffff:192.0.2.10'],
            [false, ''],
            [false, 'not-an-ip'],
            [false, '10.0.0.0/8'],
            [false, '10.0.0'],
            [false, '256.0.0.1'],
            [false, '2001:db8::/32'],
            [false, '192.0.2.10%'],
        ];
    }
}
