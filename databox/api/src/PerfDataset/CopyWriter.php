<?php

declare(strict_types=1);

namespace App\PerfDataset;

/**
 * Writes one file of a dump: COPY blocks in text format, then single-line SQL statements.
 *
 * Rows are buffered per table and flushed as one COPY block per table, in the order of
 * DatasetSchema::COLUMNS, so that every flush satisfies the foreign keys on its own.
 * The file is written under a temporary name and renamed on close: a file bearing its final name is complete.
 */
final class CopyWriter
{
    private const array ESCAPES = ['\\' => '\\\\', "\t" => '\\t', "\n" => '\\n', "\r" => '\\r'];

    /** @var resource */
    private $handle;

    /** @var array<string, string> */
    private array $buffers = [];

    /** @var list<string> */
    private array $statements = [];

    /** @var array<string, int> */
    private array $counts = [];

    private readonly string $tmpPath;

    public function __construct(private readonly string $path, int $gzipLevel = 1)
    {
        $this->tmpPath = $path.'.tmp';
        $handle = $gzipLevel > 0
            ? gzopen($this->tmpPath, 'wb'.min(9, $gzipLevel))
            : fopen($this->tmpPath, 'wb');
        if (false === $handle) {
            throw new \RuntimeException(sprintf('Cannot write "%s"', $this->tmpPath));
        }
        $this->handle = $handle;
    }

    /**
     * Value of a column in COPY text format.
     */
    public static function value(mixed $value): string
    {
        return match (true) {
            null === $value => '\\N',
            is_bool($value) => $value ? 't' : 'f',
            is_int($value), is_float($value) => (string) $value,
            is_array($value) => strtr(self::json($value), self::ESCAPES),
            default => strtr((string) $value, self::ESCAPES),
        };
    }

    /**
     * @param array<array-key, mixed> $value
     */
    public static function json(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
    }

    /**
     * Adds a row given by column name. A column left out is NULL; an unknown one is refused.
     *
     * @param array<string, mixed> $values
     */
    public function row(string $table, array $values): void
    {
        $line = '';
        foreach (DatasetSchema::columns($table) as $column) {
            $line .= "\t".self::value($values[$column] ?? null);
            unset($values[$column]);
        }
        if ([] !== $values) {
            throw new \InvalidArgumentException(sprintf('Unknown column(s) "%s" of table "%s"', implode('", "', array_keys($values)), $table));
        }

        $this->buffers[$table] = ($this->buffers[$table] ?? '').substr($line, 1)."\n";
        $this->counts[$table] = ($this->counts[$table] ?? 0) + 1;
    }

    /**
     * Adds rows already written in COPY text format, in the column order of the table.
     */
    public function lines(string $table, string $lines, int $count): void
    {
        $this->buffers[$table] = ($this->buffers[$table] ?? '').$lines;
        $this->counts[$table] = ($this->counts[$table] ?? 0) + $count;
    }

    /**
     * Adds a statement run after the rows buffered so far.
     */
    public function statement(string $sql): void
    {
        if (str_contains($sql, "\n")) {
            throw new \InvalidArgumentException('A statement must hold on one line');
        }
        $this->statements[] = rtrim($sql, ';').';';
    }

    public function comment(string $text): void
    {
        $this->write('-- '.strtr($text, ["\n" => ' '])."\n");
    }

    public function flush(): void
    {
        foreach (DatasetSchema::COLUMNS as $table => $columns) {
            if (!isset($this->buffers[$table])) {
                continue;
            }
            $this->write(sprintf("COPY \"%s\" (%s) FROM stdin;\n", $table, DatasetSchema::quotedColumns($table)));
            $this->write($this->buffers[$table]);
            $this->write("\\.\n");
        }
        $this->buffers = [];

        if ([] !== $this->statements) {
            $this->write(implode("\n", $this->statements)."\n");
            $this->statements = [];
        }
    }

    /**
     * @return array<string, int> rows written, by table
     */
    public function close(): array
    {
        $this->flush();
        fclose($this->handle);
        if (!rename($this->tmpPath, $this->path)) {
            throw new \RuntimeException(sprintf('Cannot rename "%s"', $this->tmpPath));
        }

        return $this->counts;
    }

    private function write(string $data): void
    {
        if (false === fwrite($this->handle, $data)) {
            throw new \RuntimeException(sprintf('Cannot write to "%s": disk full?', $this->tmpPath));
        }
    }
}
