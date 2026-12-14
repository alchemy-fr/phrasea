<?php

declare(strict_types=1);

namespace App\Tests\Unit\Integration\RemoteInbox;

use App\Integration\Core\RemoteInbox\RemoteInboxLayout;
use League\Flysystem\Filesystem;
use League\Flysystem\Local\LocalFilesystemAdapter;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem as LocalFilesystem;

final class RemoteInboxLayoutTest extends TestCase
{
    private string $dir;
    private Filesystem $filesystem;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/remote-inbox-layout-'.bin2hex(random_bytes(4));
        $this->filesystem = new Filesystem(new LocalFilesystemAdapter($this->dir));
        $this->now = new \DateTimeImmutable('2026-12-09 10:00:00');
    }

    protected function tearDown(): void
    {
        (new LocalFilesystem())->remove($this->dir);
    }

    public function testPaths(): void
    {
        $layout = new RemoteInboxLayout(incomingDir: 'in', processedDir: 'in/done', failedDir: 'failed');

        $this->assertSame('a/b', RemoteInboxLayout::normalizeDir(' /a//./b/ '));
        $this->assertSame('x/a.jpg', $layout->toRelative('in/x/a.jpg'));
        $this->assertTrue($layout->isExcluded('in/done'));
        $this->assertTrue($layout->isExcluded('in/done/2026-12-09/a.jpg'));
        $this->assertTrue($layout->isExcluded('failed/a.jpg'));
        $this->assertFalse($layout->isExcluded('in/done2/a.jpg'));
        $this->assertTrue($layout->isIgnored('.hidden/a.jpg'));
        $this->assertTrue($layout->isIgnored('x/a.jpg.part'));
        $this->assertTrue($layout->isIgnored('a.jpg.error.txt'));
        $this->assertTrue($layout->isIgnored('manifest.csv.errors.csv'));
        $this->assertFalse($layout->isIgnored('x/a.jpg'));
        $this->assertSame('in/done/2026-12-09/x/a.jpg', $layout->getTarget('in/done', 'in/x/a.jpg', $this->now));
        $this->assertSame('failed/x/a.jpg', (new RemoteInboxLayout(incomingDir: 'in', datedSubfolders: false))->getTarget('failed', 'in/x/a.jpg', $this->now));
    }

    public function testSettleSuccessMovesTheFileAndItsSidecars(): void
    {
        $this->filesystem->write('in/x/a.jpg', 'a');
        $this->filesystem->write('in/x/a.jpg.json', '{}');
        $this->filesystem->write('done/x/a.jpg', 'previous');

        $layout = new RemoteInboxLayout(incomingDir: 'in', processedDir: 'done', datedSubfolders: false);
        $this->assertTrue($layout->settleSuccess($this->filesystem, 'in/x/a.jpg', ['in/x/a.jpg.json'], $this->now));

        $this->assertFalse($this->filesystem->fileExists('in/x/a.jpg'));
        $this->assertSame('a', $this->filesystem->read('done/x/a.jpg'));
        $this->assertSame('{}', $this->filesystem->read('done/x/a.jpg.json'));
    }

    public function testSettleSuccessDeleteOrKeep(): void
    {
        $this->filesystem->write('a.jpg', 'a');
        $this->filesystem->write('a.jpg.md5', 'x');

        $this->assertFalse((new RemoteInboxLayout(onSuccess: RemoteInboxLayout::ON_SUCCESS_KEEP))->settleSuccess($this->filesystem, 'a.jpg', ['a.jpg.md5'], $this->now));
        $this->assertTrue($this->filesystem->fileExists('a.jpg'));

        $this->assertTrue((new RemoteInboxLayout(onSuccess: RemoteInboxLayout::ON_SUCCESS_DELETE))->settleSuccess($this->filesystem, 'a.jpg', ['a.jpg.md5'], $this->now));
        $this->assertFalse($this->filesystem->fileExists('a.jpg'));
        $this->assertFalse($this->filesystem->fileExists('a.jpg.md5'));
    }

    public function testSettleFailureThenRestore(): void
    {
        $this->filesystem->write('in/a.jpg', 'a');
        $this->filesystem->write('in/a.jpg.sha256', 'x');
        $layout = new RemoteInboxLayout(incomingDir: 'in');

        $movedTo = $layout->settleFailure($this->filesystem, 'in/a.jpg', ['in/a.jpg.sha256'], 'Checksum mismatch', $this->now);

        $this->assertSame('failed/2026-12-09/a.jpg', $movedTo);
        $this->assertFalse($this->filesystem->fileExists('in/a.jpg'));
        $this->assertTrue($this->filesystem->fileExists('failed/2026-12-09/a.jpg.sha256'));
        $this->assertSame("Checksum mismatch\n", $this->filesystem->read('failed/2026-12-09/a.jpg.error.txt'));

        $layout->restoreFailed($this->filesystem, $movedTo, 'in/a.jpg', ['in/a.jpg.sha256']);

        $this->assertSame('a', $this->filesystem->read('in/a.jpg'));
        $this->assertTrue($this->filesystem->fileExists('in/a.jpg.sha256'));
        $this->assertFalse($this->filesystem->fileExists('failed/2026-12-09/a.jpg.error.txt'));
    }

    public function testSettleFailureKeepsTheFile(): void
    {
        $this->filesystem->write('a.jpg', 'a');
        $layout = new RemoteInboxLayout(onFailure: RemoteInboxLayout::ON_FAILURE_KEEP);

        $this->assertNull($layout->settleFailure($this->filesystem, 'a.jpg', [], 'error', $this->now));
        $this->assertTrue($this->filesystem->fileExists('a.jpg'));
        $this->assertFalse($this->filesystem->fileExists('a.jpg.error.txt'));
    }
}
