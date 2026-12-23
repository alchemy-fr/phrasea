<?php

declare(strict_types=1);

namespace App\PerfDataset;

/**
 * Reads a dump file written by CopyWriter: comments, COPY blocks, single-line statements.
 */
final class DumpReader
{
    private const array UNESCAPES = ['\\\\' => '\\', '\\t' => "\t", '\\n' => "\n", '\\r' => "\r"];

    /**
     * @param callable(string $table, string $quotedColumns, string $lines): void $onCopy      called with complete rows,
     *                                                                                         several times for a big block
     * @param callable(string $sql): void                                         $onStatement
     */
    public static function read(string $path, callable $onCopy, callable $onStatement, int $chunkBytes = 4_194_304): void
    {
        $handle = str_ends_with($path, '.gz') ? gzopen($path, 'rb') : fopen($path, 'rb');
        if (false === $handle) {
            throw new \RuntimeException(sprintf('Cannot read "%s"', $path));
        }

        try {
            while (false !== $line = fgets($handle)) {
                if ("\n" === $line || str_starts_with($line, '--')) {
                    continue;
                }
                if (!str_starts_with($line, 'COPY ')) {
                    $onStatement(rtrim($line, "\n"));
                    continue;
                }
                if (1 !== preg_match('/^COPY "([a-z_]+)" \((.+)\) FROM stdin;$/', rtrim($line, "\n"), $match)) {
                    throw new \RuntimeException(sprintf('Unexpected COPY line in "%s": %s', $path, $line));
                }

                $chunk = '';
                $ended = false;
                while (false !== $row = fgets($handle)) {
                    if ("\\.\n" === $row) {
                        $ended = true;
                        break;
                    }
                    $chunk .= $row;
                    if (strlen($chunk) >= $chunkBytes) {
                        $onCopy($match[1], $match[2], $chunk);
                        $chunk = '';
                    }
                }
                if (!$ended) {
                    throw new \RuntimeException(sprintf('Truncated COPY block of "%s" in "%s"', $match[1], $path));
                }
                if ('' !== $chunk) {
                    $onCopy($match[1], $match[2], $chunk);
                }
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Values of a row in COPY text format, NULL included.
     *
     * @return list<string|null>
     */
    public static function decode(string $line): array
    {
        $values = [];
        foreach (explode("\t", rtrim($line, "\n")) as $value) {
            $values[] = '\\N' === $value ? null : strtr($value, self::UNESCAPES);
        }

        return $values;
    }

    /**
     * @return list<string>
     */
    public static function columnNames(string $quotedColumns): array
    {
        return explode('","', trim($quotedColumns, '"'));
    }
}
