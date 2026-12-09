<?php

declare(strict_types=1);

namespace App\Integration\Core\RemoteInbox;

/**
 * Reads the manifest of a delivery: one row per file, as CSV (a header row naming the
 * fields), NDJSON (one JSON object per line) or JSON (a list of objects, or {"assets": [...]}),
 * told by its extension.
 */
final class ManifestReader
{
    private const string UTF8_BOM = "\xEF\xBB\xBF";

    /**
     * @param string|null $csvDelimiter null to detect "," or ";" from the header row
     *
     * @return list<array<string, mixed>>
     *
     * @throws \InvalidArgumentException when the manifest cannot be read
     */
    public static function read(string $content, string $path, ?string $csvDelimiter = null): array
    {
        if (str_starts_with($content, self::UTF8_BOM)) {
            $content = substr($content, strlen(self::UTF8_BOM));
        }

        return match (strtolower(pathinfo($path, PATHINFO_EXTENSION))) {
            'csv' => self::readCsv($content, $csvDelimiter),
            'ndjson', 'jsonl' => self::readNdjson($content),
            'json' => self::readJson($content),
            default => throw new \InvalidArgumentException(sprintf('Unsupported manifest format "%s": use CSV, NDJSON or JSON', basename($path))),
        };
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function readCsv(string $content, ?string $delimiter): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $content);
        $headerLine = '';
        while (!empty($lines) && '' === trim($headerLine)) {
            $headerLine = (string) array_shift($lines);
        }
        if ('' === trim($headerLine)) {
            return [];
        }

        $delimiter ??= substr_count($headerLine, ';') > substr_count($headerLine, ',') ? ';' : ',';

        $stream = fopen('php://memory', 'w+');
        fwrite($stream, $content);
        rewind($stream);

        try {
            $header = null;
            $rows = [];
            while (false !== $values = fgetcsv($stream, null, $delimiter, '"', '')) {
                if ([null] === $values) {
                    continue;
                }
                if (null === $header) {
                    $header = array_map(static fn (?string $name): string => trim((string) $name), $values);

                    continue;
                }

                $row = [];
                foreach ($header as $i => $name) {
                    $value = trim((string) ($values[$i] ?? ''));
                    if ('' !== $name && '' !== $value) {
                        $row[$name] = $value;
                    }
                }
                $rows[] = $row;
            }

            return $rows;
        } finally {
            fclose($stream);
        }
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function readNdjson(string $content): array
    {
        $rows = [];
        foreach (preg_split('/\r\n|\r|\n/', $content) as $i => $line) {
            $line = trim($line);
            if ('' === $line) {
                continue;
            }

            $rows[] = self::checkObject(self::decode($line, sprintf('line %d', $i + 1)), sprintf('line %d', $i + 1));
        }

        return $rows;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private static function readJson(string $content): array
    {
        $data = self::decode($content, 'manifest');
        if (is_array($data) && !array_is_list($data) && array_key_exists('assets', $data)) {
            $data = $data['assets'];
        }
        if (!is_array($data) || !array_is_list($data)) {
            throw new \InvalidArgumentException('The JSON manifest must contain a list of objects, or an object with an "assets" list');
        }

        return array_map(static fn (mixed $row, int $i): array => self::checkObject($row, sprintf('entry %d', $i + 1)), $data, array_keys($data));
    }

    private static function decode(string $json, string $where): mixed
    {
        try {
            return json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \InvalidArgumentException(sprintf('Invalid JSON (%s): %s', $where, $e->getMessage()), 0, $e);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private static function checkObject(mixed $row, string $where): array
    {
        if (!is_array($row) || ([] !== $row && array_is_list($row))) {
            throw new \InvalidArgumentException(sprintf('Invalid manifest (%s): a JSON object is expected', $where));
        }

        return $row;
    }
}
