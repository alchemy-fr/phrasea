<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Export;

use App\Service\Export\ArchivePathRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ArchivePathRegistryTest extends TestCase
{
    public function testCollisionsAreSuffixedCaseInsensitively(): void
    {
        $registry = new ArchivePathRegistry();

        $this->assertSame('a.jpg', $registry->reserve('a.jpg'));
        $this->assertSame('A-2.JPG', $registry->reserve('A.JPG'));
        $this->assertSame('a-3.jpg', $registry->reserve('a.jpg'));
    }

    public function testNameWithoutExtension(): void
    {
        $registry = new ArchivePathRegistry();

        $this->assertSame('name', $registry->reserve('name'));
        $this->assertSame('name-2', $registry->reserve('name'));
    }

    public function testSameNameInOtherDirectories(): void
    {
        $registry = new ArchivePathRegistry();

        $this->assertSame('x/a.jpg', $registry->reserve('x/a.jpg'));
        $this->assertSame('y/a.jpg', $registry->reserve('y/a.jpg'));
        $this->assertSame('x/a-2.jpg', $registry->reserve('x/a.jpg'));
    }

    public function testReleasedPathIsFreeAgain(): void
    {
        $registry = new ArchivePathRegistry();

        $this->assertSame('a.jpg', $registry->reserve('a.jpg'));
        $registry->release('a.jpg');
        $this->assertSame('a.jpg', $registry->reserve('a.jpg'));
        $this->assertSame('a-2.jpg', $registry->reserve('a.jpg'));
        $registry->release('a-2.jpg');
        $this->assertSame('a-2.jpg', $registry->reserve('a.jpg'));
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function cleanedPaths(): array
    {
        return [
            'windows forbidden characters' => ['a<b>c:d"e|f?g*h.jpg', 'a-b-c-d-e-f-g-h.jpg'],
            'drive letter' => ['C:/x.jpg', 'C-/x.jpg'],
            'trailing dots and spaces' => ['dir. /name . .', 'dir/name'],
            'reserved name' => ['CON.jpg', 'CON-.jpg'],
            'reserved name without extension' => ['nul', 'nul-'],
            'reserved directory' => ['com1/lpt9.tar.gz', 'com1-/lpt9-.tar.gz'],
            'not reserved' => ['CONSOLE.jpg', 'CONSOLE.jpg'],
            'control characters' => ["a\tb\x7F.jpg", 'a-b-.jpg'],
        ];
    }

    #[DataProvider('cleanedPaths')]
    public function testPathsAreCleaned(string $path, string $expected): void
    {
        $this->assertSame($expected, new ArchivePathRegistry()->reserve($path));
    }

    public function testLongNamesAreTruncatedKeepingTheExtension(): void
    {
        $registry = new ArchivePathRegistry();

        $path = $registry->reserve(str_repeat('é', 150).'.jpeg');
        $this->assertLessThanOrEqual(200, strlen($path));
        $this->assertStringEndsWith('.jpeg', $path);
        $this->assertTrue(mb_check_encoding($path, 'UTF-8'), 'Multibyte characters are not cut');

        $second = $registry->reserve(str_repeat('é', 150).'.jpeg');
        $this->assertLessThanOrEqual(200, strlen($second));
        $this->assertStringEndsWith('-2.jpeg', $second);

        $dir = $registry->reserve(str_repeat('d', 300).'/a.jpg');
        $this->assertSame(str_repeat('d', 200).'/a.jpg', $dir);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unsafePaths(): array
    {
        return [
            'empty' => [''],
            'absolute' => ['/etc/passwd'],
            'empty segment' => ['a//b'],
            'current directory' => ['a/./b'],
            'parent directory' => ['../x'],
            'parent directory inside' => ['a/../../x'],
            'backslash' => ['..\\x'],
            'nul byte' => ["x\0y"],
            'only dots' => ['a/...'],
        ];
    }

    #[DataProvider('unsafePaths')]
    public function testUnsafePathsAreRefused(string $path): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new ArchivePathRegistry()->reserve($path);
    }
}
