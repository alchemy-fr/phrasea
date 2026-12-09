<?php

declare(strict_types=1);

namespace App\Tests\Functional\Rendition;

use Alchemy\RenditionFactory\Transformer\Document\Libreoffice\PdfConverter;
use App\Tests\Unit\Rendition\DocumentToPdfTestTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Conversions running LibreOffice (skipped where it is not installed), and the timeout of a
 * conversion, which lasts at least a second.
 */
class DocumentToPdfConversionTest extends TestCase
{
    use DocumentToPdfTestTrait;

    public function testTimeoutKillsTheWholeProcessTree(): void
    {
        $this->createCreator(new PdfConverter($this->createFakeLibreoffice(hang: true)));

        try {
            $this->convert($this->createDocument('txt'), 'text/plain', ['timeout' => 1]);
            $this->fail('The conversion must time out');
        } catch (ProcessTimedOutException) {
        }

        $pids = array_map(intval(...), file($this->reportDir.'/pids', FILE_IGNORE_NEW_LINES));
        $this->assertCount(2, $pids);
        $this->waitForProcessesToEnd($pids);
        foreach ($pids as $pid) {
            $this->assertFalse($this->isProcessAlive($pid), sprintf('Process %d survived the timeout', $pid));
        }
    }

    /**
     * @return iterable<string, array{0: string, 1: string}>
     */
    public static function getRealConversions(): iterable
    {
        yield 'docx' => ['docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'];
        yield 'odt' => ['odt', 'application/vnd.oasis.opendocument.text'];
        yield 'rtf' => ['rtf', 'text/rtf'];
        yield 'txt' => ['txt', 'text/plain'];
        yield 'docx declared as a PDF' => ['docx', 'application/pdf'];
    }

    #[DataProvider('getRealConversions')]
    public function testLibreofficeConvertsTheDocument(string $kind, string $declaredType): void
    {
        $this->createCreator($this->createRealConverter());

        $output = $this->convert($this->createDocument($kind), $declaredType, ['timeout' => 120]);

        $this->assertSame('application/pdf', $output->getType());
        $this->assertStringStartsWith('%PDF-', file_get_contents($output->getPath()));
        $this->assertSame(
            [basename($output->getPath())],
            array_values(array_diff(scandir(dirname($output->getPath())), ['.', '..'])),
            'Nothing is left in the working directory but the PDF',
        );
        $this->assertSame([], $this->findLibreofficeProcesses(), 'No LibreOffice process survives the conversion');
    }

    /**
     * @return iterable<string, array{0: string}>
     */
    public static function getLinkedImageDocuments(): iterable
    {
        yield 'docx' => ['docx'];
        yield 'odt' => ['odt'];
    }

    #[DataProvider('getLinkedImageDocuments')]
    public function testLinkedImagesAreNotFetched(string $kind): void
    {
        $this->createCreator($this->createRealConverter());

        $server = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertNotFalse($server, $errstr);
        stream_set_blocking($server, false);
        $port = (int) substr(strrchr(stream_socket_get_name($server, false), ':'), 1);

        try {
            $path = $this->workDir.'/inputs/'.uniqid('linked-').'.'.$kind;
            'docx' === $kind
                ? self::writeDocx($path, 'Linked image', sprintf('http://127.0.0.1:%d/image.png', $port))
                : self::writeOdt($path, 'Linked image', sprintf('http://127.0.0.1:%d/image.png', $port));

            $output = $this->convert($path, 'application/octet-stream', ['timeout' => 120]);

            $this->assertStringStartsWith('%PDF-', file_get_contents($output->getPath()));
            $this->assertFalse(@stream_socket_accept($server, 0), 'LibreOffice must not reach the network');
        } finally {
            fclose($server);
        }
    }

    private function createRealConverter(): PdfConverter
    {
        if (null === (new ExecutableFinder())->find('libreoffice')) {
            $this->markTestSkipped('LibreOffice is not installed');
        }

        return new PdfConverter();
    }

    /**
     * @param int[] $pids
     */
    private function waitForProcessesToEnd(array $pids): void
    {
        $deadline = microtime(true) + 5;
        while (microtime(true) < $deadline && array_filter($pids, $this->isProcessAlive(...))) {
            usleep(50_000);
        }
    }

    private function isProcessAlive(int $pid): bool
    {
        $stat = @file_get_contents('/proc/'.$pid.'/stat');
        if (false === $stat) {
            return false;
        }

        // A zombie is dead, only waiting for its parent to reap it
        return 'Z' !== substr($stat, strrpos($stat, ')') + 2, 1);
    }

    /**
     * @return int[]
     */
    private function findLibreofficeProcesses(): array
    {
        $pids = [];
        foreach (glob('/proc/[0-9]*/comm') as $comm) {
            $pid = (int) basename(dirname($comm));
            $name = (string) @file_get_contents($comm);
            if ((str_starts_with($name, 'soffice') || str_starts_with($name, 'oosplash')) && $this->isProcessAlive($pid)) {
                $pids[] = $pid;
            }
        }

        return $pids;
    }
}
