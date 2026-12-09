<?php

declare(strict_types=1);

namespace App\Tests\Unit\Util;

use App\Util\Checksum;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ChecksumTest extends TestCase
{
    private const string SHA256 = '2cf24dba5fb0a30e26e83b2ac5b9e29e1b161e5c1fa7425e73043362938b9824';
    private const string MD5 = '5d41402abc4b2a76b9719d911017c592';

    public function testNormalize(): void
    {
        $this->assertSame('sha256:'.self::SHA256, Checksum::normalize(strtoupper(self::SHA256)));
        $this->assertSame('sha256:'.self::SHA256, Checksum::normalize(' SHA256 : '.self::SHA256));
        $this->assertSame('md5:'.self::MD5, Checksum::normalize(self::MD5, Checksum::MD5));
        $this->assertSame('md5:'.self::MD5, Checksum::normalize('md5:'.self::MD5));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function provideInvalidChecksums(): iterable
    {
        yield 'unknown algorithm' => ['crc32:1234abcd', 'Unsupported checksum algorithm "crc32"'];
        yield 'wrong length' => ['sha256:'.self::MD5, 'Invalid sha256 checksum: 64 hexadecimal characters expected'];
        yield 'not hexadecimal' => [str_repeat('z', 64), 'Invalid sha256 checksum'];
        yield 'empty' => ['', 'Invalid sha256 checksum'];
    }

    #[DataProvider('provideInvalidChecksums')]
    public function testInvalidChecksum(string $value, string $expectedMessage): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($expectedMessage);

        Checksum::normalize($value);
    }

    public function testCheckFile(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'checksum');
        file_put_contents($path, 'hello');
        try {
            $this->assertNull(Checksum::checkFile($path, 'sha256:'.self::SHA256));
            $this->assertNull(Checksum::checkFile($path, 'md5:'.self::MD5));
            $this->assertSame(
                sprintf('Checksum mismatch: expected md5:%s, got md5:%s', str_repeat('0', 32), self::MD5),
                Checksum::checkFile($path, 'md5:'.str_repeat('0', 32)),
            );
        } finally {
            unlink($path);
        }
    }
}
