<?php

declare(strict_types=1);

namespace App\Tests\Unit\Integration\Core\TextExtraction;

use App\Integration\Core\TextExtraction\PdfPageLimiter;
use App\Service\Storage\TemporaryFiles;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\ExecutableFinder;
use Symfony\Component\Process\Process;

/**
 * Runs the Ghostscript of the API image, skipped where it is not installed.
 */
class PdfPageLimiterTest extends TestCase
{
    private string $directory;
    private PdfPageLimiter $limiter;

    protected function setUp(): void
    {
        if (null === (new ExecutableFinder())->find('gs')) {
            $this->markTestSkipped('Ghostscript is not installed');
        }

        $this->directory = sys_get_temp_dir().'/pdf-limiter-'.bin2hex(random_bytes(6));
        mkdir($this->directory);
        $this->limiter = new PdfPageLimiter(new TemporaryFiles($this->directory.'/tmp'));
    }

    protected function tearDown(): void
    {
        if (!isset($this->directory)) {
            return;
        }

        array_map(unlink(...), glob($this->directory.'/{,tmp/}*.pdf', GLOB_BRACE) ?: []);
        @rmdir($this->directory.'/tmp');
        @rmdir($this->directory);
    }

    public function testALongerPdfIsCutToItsFirstPages(): void
    {
        $pdf = $this->createPdf(3);
        $this->assertSame(3, $this->limiter->countPages($pdf));

        $limited = $this->limiter->limit($pdf, 2);

        $this->assertNotNull($limited);
        $this->assertStringStartsWith($this->directory.'/tmp/', $limited);
        $this->assertSame(2, $this->limiter->countPages($limited));
        $this->assertSame(3, $this->limiter->countPages($pdf), 'The original file is left as is');
    }

    public function testAShorterPdfIsKept(): void
    {
        $pdf = $this->createPdf(3);
        $content = file_get_contents($pdf);

        $this->assertNull($this->limiter->limit($pdf, 5));
        $this->assertNull($this->limiter->limit($pdf, 3));
        $this->assertSame($content, file_get_contents($pdf));
    }

    public function testAFileThatIsNotAPdfHasNoPageCount(): void
    {
        $path = $this->directory.'/broken (1).pdf';
        file_put_contents($path, 'not a PDF');

        $this->assertNull($this->limiter->countPages($path));
        $this->assertNull($this->limiter->limit($path, 1));
    }

    private function createPdf(int $pages): string
    {
        $path = $this->directory.'/document (draft).pdf';
        $postScript = '/Helvetica findfont 20 scalefont setfont';
        for ($i = 1; $i <= $pages; ++$i) {
            $postScript .= sprintf(' 72 700 moveto (Page %d) show showpage', $i);
        }

        new Process(['gs', '-q', '-dSAFER', '-dNOPAUSE', '-dBATCH', '-sDEVICE=pdfwrite', '-sOutputFile='.$path, '-c', $postScript])->mustRun();

        return $path;
    }
}
