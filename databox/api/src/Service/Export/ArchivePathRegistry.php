<?php

declare(strict_types=1);

namespace App\Service\Export;

/**
 * The paths of the entries of an archive being built, so that no entry overwrites another.
 *
 * The paths are made safe to extract on any system: each segment is cleaned of what Windows
 * refuses or silently changes, and compared case-insensitively (the file systems of Windows
 * and macOS are). A path taken already gets a "-2", "-3"… suffix before its extension.
 */
final class ArchivePathRegistry
{
    /**
     * In bytes: most file systems limit a name to 255.
     */
    private const int MAX_SEGMENT_LENGTH = 200;

    /**
     * Device names Windows refuses as a file or directory name, whatever its extension.
     */
    private const string WINDOWS_RESERVED_NAMES = '/^(CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?=\.|$)/i';

    /**
     * @var array<string, true> indexed by lowercase path
     */
    private array $paths = [];

    /**
     * @param string $relativePath "/" separated
     *
     * @return string the path reserved, unique in the archive
     *
     * @throws \InvalidArgumentException when the path cannot be made safe
     */
    public function reserve(string $relativePath): string
    {
        $segments = explode('/', $relativePath);
        $last = count($segments) - 1;
        foreach ($segments as $i => $segment) {
            $segments[$i] = self::cleanSegment($segment, $i === $last);
        }
        $path = implode('/', $segments);

        $fileName = $segments[$last];
        $dir = $last > 0 ? implode('/', array_slice($segments, 0, $last)).'/' : '';
        [$name, $extension] = self::splitExtension($fileName);

        $candidate = $path;
        for ($n = 2; isset($this->paths[mb_strtolower($candidate)]); ++$n) {
            $suffix = '-'.$n;
            $candidate = $dir.mb_strcut($name, 0, self::MAX_SEGMENT_LENGTH - strlen($suffix) - strlen($extension)).$suffix.$extension;
        }

        $this->paths[mb_strtolower($candidate)] = true;

        return $candidate;
    }

    public function release(string $relativePath): void
    {
        unset($this->paths[mb_strtolower($relativePath)]);
    }

    private static function cleanSegment(string $segment, bool $isFileName): string
    {
        if ('' === $segment || '.' === $segment || '..' === $segment) {
            throw new \InvalidArgumentException(sprintf('Invalid archive path segment "%s"', $segment));
        }
        if (preg_match('#[/\\\\\x00]#', $segment)) {
            throw new \InvalidArgumentException('The archive path segment contains forbidden characters');
        }

        $segment = (string) preg_replace('/[<>:"|?*\x01-\x1F\x7F]/', '-', $segment);
        // Windows drops the trailing dots and spaces: two names differing by them would collide
        $segment = rtrim($segment, '. ');

        $segment = (string) preg_replace(self::WINDOWS_RESERVED_NAMES, '$1-', $segment);

        [$name, $extension] = $isFileName ? self::splitExtension($segment) : [$segment, ''];
        if (strlen($name.$extension) > self::MAX_SEGMENT_LENGTH) {
            if (strlen($extension) >= self::MAX_SEGMENT_LENGTH / 2) {
                $name .= $extension;
                $extension = '';
            }
            $name = rtrim(mb_strcut($name, 0, self::MAX_SEGMENT_LENGTH - strlen($extension)), '. ');
        }
        $segment = $name.$extension;

        if ('' === $segment) {
            throw new \InvalidArgumentException('The archive path segment is empty once cleaned');
        }

        return $segment;
    }

    /**
     * @return array{string, string} the name, and the extension with its dot (or an empty string)
     */
    private static function splitExtension(string $fileName): array
    {
        $dot = strrpos($fileName, '.');
        if (false === $dot || 0 === $dot) {
            return [$fileName, ''];
        }

        return [substr($fileName, 0, $dot), substr($fileName, $dot)];
    }
}
