<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Util\ArrayUtil;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ArrayUtilTest extends TestCase
{
    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     */
    #[DataProvider('arraysAreSameProvider')]
    public function testArraysAreSame(array $a, array $b, bool $expected): void
    {
        $this->assertSame($expected, ArrayUtil::arrayAreSame($a, $b));
    }

    /**
     * @return iterable<int, array{array<string, mixed>, array<string, mixed>, bool}>
     */
    public static function arraysAreSameProvider(): iterable
    {
        yield [
            [], [], true,
        ];

        yield [
            ['a' => 'a', 'b' => 'b'], ['a' => 'a', 'b' => 'b'], true,
        ];

        yield [
            ['a' => 'a', 'b' => 'b'], ['a' => 'a', 'b' => 'c'], false,
        ];

        yield [
            ['a' => 'a', 'b' => ['c']], ['a' => 'a', 'b' => ['c']], true,
        ];

        yield [
            ['a' => 'a', 'b' => ['c']], ['a' => 'a', 'b' => ['d']], false,
        ];

        yield [
            ['a' => 'a', 'b' => ['d', 'c']], ['a' => 'a', 'b' => ['c', 'd']], true,
        ];

        yield [
            ['a' => 'a', 'b' => [
                [3, 4], [1, 2],
            ]], ['a' => 'a', 'b' => [
                [2, 1], [4, 3],
            ]], true,
        ];
    }
}
