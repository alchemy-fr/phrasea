<?php

declare(strict_types=1);

namespace App\Integration\Core\RemoteInbox;

/**
 * The regular expressions of a remote inbox, written without delimiters and matched against the
 * path of a file relative to the incoming directory (e.g. "brand-a/2026/sku-123_front.jpg").
 */
final class PathPatternMatcher
{
    public static function compile(string $pattern): string
    {
        return '#'.str_replace('#', '\#', $pattern).'#u';
    }

    public static function isValid(string $pattern): bool
    {
        return false !== @preg_match(self::compile($pattern), '');
    }

    /**
     * @param list<string> $patterns
     */
    public static function matchesAny(array $patterns, string $relativePath): bool
    {
        foreach ($patterns as $pattern) {
            if (1 === preg_match(self::compile($pattern), $relativePath)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The fields of a file: "path", "dir", "filename", "basename" and "extension", then the named
     * groups of the first pattern matching its path.
     *
     * @param list<string> $patterns
     *
     * @return array<string, string>
     */
    public static function extract(array $patterns, string $relativePath): array
    {
        $fields = self::getStandardFields($relativePath);

        foreach ($patterns as $pattern) {
            if (1 !== preg_match(self::compile($pattern), $relativePath, $matches)) {
                continue;
            }
            foreach ($matches as $name => $value) {
                if (is_string($name) && '' !== $value) {
                    $fields[$name] = $value;
                }
            }

            break;
        }

        return $fields;
    }

    /**
     * @return array{path: string, dir: string, filename: string, basename: string, extension: string}
     */
    public static function getStandardFields(string $relativePath): array
    {
        $dir = dirname($relativePath);
        $filename = basename($relativePath);
        $extension = pathinfo($filename, PATHINFO_EXTENSION);

        return [
            'path' => $relativePath,
            'dir' => '.' === $dir ? '' : $dir,
            'filename' => $filename,
            'basename' => '' !== $extension ? substr($filename, 0, -strlen($extension) - 1) : $filename,
            'extension' => $extension,
        ];
    }
}
