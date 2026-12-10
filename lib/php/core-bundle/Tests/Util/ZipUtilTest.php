<?php

declare(strict_types=1);

namespace Alchemy\CoreBundle\Tests\Util;

use Alchemy\CoreBundle\Util\FilesystemUtils;
use Alchemy\CoreBundle\Util\ZipUtil;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ZipUtilTest extends TestCase
{
    private string $workDir;

    protected function setUp(): void
    {
        $this->workDir = sys_get_temp_dir().'/'.uniqid('zip-util-test', true);
        mkdir($this->workDir.'/src/sub/deep', 0777, true);
    }

    protected function tearDown(): void
    {
        FilesystemUtils::rrmdir($this->workDir);
    }

    public function testZipDirectoryWithSubDirectories(): void
    {
        file_put_contents($this->workDir.'/src/a.txt', 'A');
        file_put_contents($this->workDir.'/src/sub/b.txt', 'B');
        mkdir($this->workDir.'/src/empty');

        $archive = $this->workDir.'/out.zip';
        ZipUtil::zipDirectory($this->workDir.'/src', $archive);

        $this->assertSame([
            'a.txt',
            'empty/',
            'sub/',
            'sub/b.txt',
            'sub/deep/',
        ], $this->listEntries($archive));
        $this->assertSame('B', $this->readEntry($archive, 'sub/b.txt'));
    }

    public function testZipDirectoryWithRootDir(): void
    {
        file_put_contents($this->workDir.'/src/a.txt', 'A');
        file_put_contents($this->workDir.'/src/sub/b.txt', 'B');

        $archive = $this->workDir.'/out.zip';
        ZipUtil::zipDirectory($this->workDir.'/src', $archive, 'content');

        $this->assertSame([
            'content/a.txt',
            'content/sub/',
            'content/sub/b.txt',
            'content/sub/deep/',
        ], $this->listEntries($archive));
        $this->assertSame('A', $this->readEntry($archive, 'content/a.txt'));
    }

    public function testSymbolicLinksAreSkipped(): void
    {
        mkdir($this->workDir.'/outside');
        file_put_contents($this->workDir.'/outside/secret.txt', 'S');
        file_put_contents($this->workDir.'/src/a.txt', 'A');
        symlink($this->workDir.'/outside/secret.txt', $this->workDir.'/src/link.txt');
        symlink($this->workDir.'/outside', $this->workDir.'/src/sub/linked-dir');

        $archive = $this->workDir.'/out.zip';
        ZipUtil::zipDirectory($this->workDir.'/src', $archive);

        $this->assertSame([
            'a.txt',
            'sub/',
            'sub/deep/',
        ], $this->listEntries($archive));
    }

    public function testExistingArchiveIsOverwritten(): void
    {
        file_put_contents($this->workDir.'/src/a.txt', 'A');
        $archive = $this->workDir.'/out.zip';
        file_put_contents($archive, 'not a zip');

        ZipUtil::zipDirectory($this->workDir.'/src', $archive);

        $this->assertContains('a.txt', $this->listEntries($archive));
    }

    public function testEmptyDirectoryThrows(): void
    {
        mkdir($this->workDir.'/empty');
        $archive = $this->workDir.'/out.zip';

        $this->expectException(\RuntimeException::class);
        try {
            ZipUtil::zipDirectory($this->workDir.'/empty', $archive);
        } finally {
            $this->assertFileDoesNotExist($archive);
        }
    }

    public function testMissingDirectoryThrows(): void
    {
        $this->expectException(\RuntimeException::class);
        ZipUtil::zipDirectory($this->workDir.'/missing', $this->workDir.'/out.zip');
    }

    #[DataProvider('getEntryNames')]
    public function testSanitizeEntryName(string $name, string $expected): void
    {
        $this->assertSame($expected, ZipUtil::sanitizeEntryName($name));
    }

    public static function getEntryNames(): array
    {
        return [
            'plain' => ['photo.jpg', 'photo.jpg'],
            'unicode' => ['Été à Paris.jpg', 'Été à Paris.jpg'],
            'unix path' => ['a/b/photo.jpg', 'photo.jpg'],
            'unix traversal' => ['../../etc/passwd', 'passwd'],
            'windows traversal' => ['..\\..\\Startup\\evil.exe', 'evil.exe'],
            'mixed separators' => ['..\\a/..\\evil.exe', 'evil.exe'],
            'drive' => ['C:\\Windows\\evil.dll', 'evil.dll'],
            'trailing separator' => ['dir\\', 'dir'],
            'control characters' => ["ev\x00il\r\n.exe\x7F", 'evil.exe'],
            'trailing dots and spaces' => ['photo.jpg. . ', 'photo.jpg'],
            'dot' => ['.', 'file'],
            'dot dot' => ['..', 'file'],
            'dots' => ['...', 'file'],
            'windows dot dot' => ['a\\..', 'file'],
            'empty' => ['', 'file'],
            'hidden file' => ['.htaccess', '.htaccess'],
        ];
    }

    public function testSanitizeEntryNameDefault(): void
    {
        $this->assertSame('terms', ZipUtil::sanitizeEntryName('/', 'terms'));
    }

    /**
     * @return list<string>
     */
    private function listEntries(string $archive): array
    {
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($archive));
        $entries = [];
        for ($i = 0; $i < $zip->numFiles; ++$i) {
            $entries[] = $zip->getNameIndex($i);
        }
        $zip->close();
        sort($entries);

        return $entries;
    }

    private function readEntry(string $archive, string $name): string|false
    {
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($archive));
        $content = $zip->getFromName($name);
        $zip->close();

        return $content;
    }
}
