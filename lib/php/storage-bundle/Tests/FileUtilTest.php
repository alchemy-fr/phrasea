<?php

declare(strict_types=1);

namespace Alchemy\StorageBundle\Tests;

use Alchemy\StorageBundle\Util\FileUtil;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FileUtilTest extends TestCase
{
    #[DataProvider('getCases')]
    public function testGetExtensionFromPath(?string $expectedExtension, string $path): void
    {
        $this->assertEquals($expectedExtension, FileUtil::getExtensionFromPath($path));
    }

    #[DataProvider('getUrlCases')]
    public function testGetExtensionFromUrl(?string $expectedExtension, string $expectedPath, string $url): void
    {
        $this->assertSame($expectedPath, FileUtil::getPathFromUrl($url));
        $this->assertSame($expectedExtension, FileUtil::getExtensionFromUrl($url));
    }

    public static function getUrlCases(): array
    {
        return [
            ['jpg', '/baz.jpg', 'https://foo.bar/baz.jpg'],
            ['jpg', '/baz.jpg', 'https://foo.bar/baz.jpg?token=secret.value'],
            ['jpg', '/baz.jpg', 'https://foo.bar/baz.jpg#page.two'],
            ['tar.gz', '/baz.tar.gz', 'https://foo.bar/baz.tar.gz?token=secret.value'],
            ['jpg', '/a/Flower Ros? and flûtes.jpg', 'https://foo.bar/a/Flower%20Ros%3F%20and%20fl%C3%BBtes.jpg?v=2'],
            [null, '/download', 'https://foo.bar/download?file=baz.jpg'],
            [null, '', 'https://foo.bar'],
            [null, '', 'https:///baz.jpg'],
        ];
    }

    #[DataProvider('getTypeCases')]
    public function testGetTypeFromExtension(?string $expectedType, ?string $extension): void
    {
        $this->assertEquals($expectedType, FileUtil::getTypeFromExtension($extension));
    }

    public static function getTypeCases(): array
    {
        return [
            ['image/jpeg', 'jpg'],
            ['application/x-gzip', 'gz'],
            ['application/x-compressed-tar', 'tar.gz'],
            ['application/x-xz-compressed-tar', 'tar.xz'],
            ['application/x-zstd-compressed-tar', 'tar.zst'],
            ['application/x-gzip', 'sql.gz'],
            ['video/x-ms-wmv', 'wmv'],
            ['video/x-ms-wmv', 'WMV'],
            ['video/mp4', 'mp4'],
            ['image/vnd.adobe.photoshop', 'psb'],
            ['audio/x-ms-wma', 'wma'],
            ['application/vnd.adobe.premiere-project', 'prproj'],
            [null, 'unknownext'],
            [null, null],
        ];
    }

    #[DataProvider('getStripExtensionCases')]
    public function testStripExtension(string $expected, string $filename): void
    {
        $this->assertEquals($expected, FileUtil::stripExtension($filename));
    }

    public static function getStripExtensionCases(): array
    {
        return [
            ['foo', 'foo.jpg'],
            ['/path/to/foo', '/path/to/foo.jpeg'],
            ['foo', 'foo.tar.gz'],
            ['FOO', 'FOO.TAR.GZ'],
            ['foo', 'foo.tar.bz2'],
            ['my.backup', 'my.backup.gz'],
            ['foo', 'foo'],
            ['foo.', 'foo.'],
            ['foo.thisistoolong', 'foo.thisistoolong'],
            ['foo.jpg?token=abc', 'foo.jpg?token=abc'],
        ];
    }

    public static function getCases(): array
    {
        return [
            ['jpg', 'foo.jpg'],
            ['jpeg', '/path/to/foo.jpeg'],
            ['prproj', 'foo.prproj'],
            [null, 'foo.toolong'],
            ['jpg', 'Flower Ros? and fl?tes.jpg'],
            ['jpg', 'what?.jpg'],
            [null, 'foo.jpg?token=abc'],
            [null, 'foo'],
            [null, '/path/to/foo'],
            [null, 'foo.'],
            [null, 'foo.thisistoolong'],
            [null, 'foo.tar.gz.thisistoolong'],
            ['tar.gz', 'foo.tar.gz'],
            ['tar.gz', '/path/to/foo.tar.gz'],
            ['tar.gz', 'FOO.TAR.GZ'],
            ['tar.bz2', 'foo.tar.bz2'],
            ['tar.xz', 'foo.tar.xz'],
            ['tar.zst', 'foo.tar.zst'],
            ['tar.lz', 'foo.tar.lz'],
            ['tar.lzma', 'foo.tar.lzma'],
            ['tar.br', 'foo.tar.br'],
            ['gz', 'foo.gz'],
            ['gz', 'my.backup.gz'],
            ['tgz', 'foo.tgz'],
            ['gz', '.tar.gz'],
        ];
    }
}
