<?php

declare(strict_types=1);

namespace App\Integration\Core\TextExtraction;

use App\Service\Storage\TemporaryFiles;
use Symfony\Component\Process\Process;

/**
 * Keeps the first pages of a PDF, with Ghostscript: Tika has no page limit of its own.
 */
readonly class PdfPageLimiter
{
    private const int COUNT_TIMEOUT = 60;
    private const int TRUNCATE_TIMEOUT = 300;

    public function __construct(
        private TemporaryFiles $temporaryFiles,
    ) {
    }

    /**
     * @return int|null null when Ghostscript cannot read the file
     */
    public function countPages(string $path): ?int
    {
        $process = new Process([
            'gs', '-q', '-dNODISPLAY', '-dSAFER',
            '--permit-file-read='.$path,
            '-c', sprintf('(%s) (r) file runpdfbegin pdfpagecount = quit', self::escapePostScriptString($path)),
        ]);
        $process->setTimeout(self::COUNT_TIMEOUT);
        $process->run();
        if (!$process->isSuccessful()) {
            return null;
        }

        // Ghostscript prints its warnings on the standard output too, before the count,
        // and 0 for a file it cannot open as a PDF
        $lines = preg_split('/\R/', trim($process->getOutput())) ?: [];
        $count = end($lines);

        return false !== $count && 1 === preg_match('/^\d+$/', $count) && (int) $count > 0 ? (int) $count : null;
    }

    /**
     * @param int|null $pages the page count of the file when already known
     *
     * @return string|null a temporary copy of the first $maxPages pages, to be deleted by the caller,
     *                     or null when the file does not have more pages (or they cannot be counted)
     */
    public function limit(string $path, int $maxPages, ?int $pages = null): ?string
    {
        $pages ??= $this->countPages($path);
        if (null === $pages || $pages <= $maxPages) {
            return null;
        }

        return $this->truncate($path, $maxPages);
    }

    private function truncate(string $path, int $maxPages): string
    {
        $output = $this->temporaryFiles->createPath('pdf-pages-', 'pdf');
        $process = new Process([
            'gs', '-q', '-dSAFER', '-dNOPAUSE', '-dBATCH',
            '-sDEVICE=pdfwrite',
            '-dFirstPage=1',
            '-dLastPage='.$maxPages,
            '-sOutputFile='.$output,
            $path,
        ]);
        $process->setTimeout(self::TRUNCATE_TIMEOUT);

        try {
            $process->mustRun();
        } catch (\Throwable $e) {
            @unlink($output);

            throw new \RuntimeException(sprintf('Unable to keep the first %d pages of the PDF: %s', $maxPages, $e->getMessage()), 0, $e);
        }

        if (!is_file($output) || 0 === filesize($output)) {
            @unlink($output);

            throw new \RuntimeException(sprintf('Unable to keep the first %d pages of the PDF: no output', $maxPages));
        }

        return $output;
    }

    private static function escapePostScriptString(string $value): string
    {
        return strtr($value, ['\\' => '\\\\', '(' => '\\(', ')' => '\\)']);
    }
}
