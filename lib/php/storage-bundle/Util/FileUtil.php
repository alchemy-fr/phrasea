<?php

declare(strict_types=1);

namespace Alchemy\StorageBundle\Util;

use Symfony\Component\Mime\MimeTypes;

final class FileUtil
{
    private const array COMPOUND_EXTENSIONS = [
        'tar.gz',
        'tar.bz2',
        'tar.xz',
        'tar.zst',
        'tar.lz',
        'tar.lzma',
        'tar.br',
    ];

    public static function isImageType(?string $mimeType): bool
    {
        return 1 === preg_match('#^image/#', $mimeType ?? '');
    }

    public static function isVideoType(?string $mimeType): bool
    {
        return 1 === preg_match('#^video/#', $mimeType ?? '');
    }

    public static function isAudioType(?string $mimeType): bool
    {
        return 1 === preg_match('#^audio/#', $mimeType ?? '');
    }

    public static function guessExtension(?string $type, ?string $path): ?string
    {
        $ext = self::getExtensionFromType($type);

        if (null === $ext) {
            if (null !== $path) {
                return self::getExtensionFromPath($path);
            }

            return null;
        }

        return $ext;
    }

    /**
     * The extension of a file name or of a path. A "?" is a character of the
     * name like any other: a URL goes through getExtensionFromUrl().
     */
    public static function getExtensionFromPath(string $path): ?string
    {
        $basename = pathinfo($path, PATHINFO_BASENAME);
        foreach (self::COMPOUND_EXTENSIONS as $compoundExtension) {
            if (preg_match('#[^.]\.'.preg_quote($compoundExtension, '#').'$#i', $basename)) {
                return self::normalizeExtension(substr($basename, -strlen($compoundExtension)));
            }
        }

        $extension = pathinfo($path, PATHINFO_EXTENSION) ?? '';
        if (!preg_match('#^[a-z0-9]{2,6}$#i', $extension)) {
            return null;
        }

        return self::normalizeExtension($extension);
    }

    public static function getExtensionFromUrl(string $url): ?string
    {
        return self::getExtensionFromPath(self::getPathFromUrl($url));
    }

    /**
     * The decoded path of a URL, without its query string nor its fragment:
     * what names the file it serves.
     */
    public static function getPathFromUrl(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);

        return is_string($path) ? rawurldecode($path) : '';
    }

    public static function getExtensionFromType(?string $type): ?string
    {
        if (null === $type) {
            return null;
        }

        $mimeTypes = new MimeTypes();

        $extensions = $mimeTypes->getExtensions($type);

        if (empty($extensions)) {
            return null;
        }

        return self::normalizeExtension($extensions[0]);
    }

    public static function getTypeFromExtension(?string $extension): ?string
    {
        if (null === $extension) {
            return null;
        }

        $types = self::getTypesFromExtension($extension);

        if (empty($types)) {
            if (false !== ($pos = strrpos($extension, '.'))) {
                return self::getTypeFromExtension(substr($extension, $pos + 1));
            }

            return null;
        }

        return $types[0];
    }

    /**
     * @return string[] the types registered for the extension, the usual one first
     */
    public static function getTypesFromExtension(string $extension): array
    {
        return PreferredMimeTypes::getDefault()->getMimeTypes($extension);
    }

    /**
     * Parses a list of types with their extensions, "type(.ext1,.ext2),type2,…"
     * (ALLOWED_FILE_TYPES, PREFERRED_FILE_TYPES).
     *
     * @return array<string, string[]> the extensions, as written, by type
     */
    public static function parseTypesWithExtensions(string $value): array
    {
        $types = [];
        preg_match_all('#([\w*]+/[\w*+.-]+)\s*(\([^)]*\))?#', $value, $matches);

        foreach ($matches[1] as $i => $type) {
            $extensions = [];
            if (!empty($matches[2][$i])) {
                $extensions = explode(',', substr($matches[2][$i], 1, -1));
            }

            $types[$type] = array_merge($types[$type] ?? [], $extensions);
        }

        return $types;
    }

    public static function stripExtension(string $filename): string
    {
        $extension = self::normalizeExtension(self::getExtensionFromPath($filename));
        if (null === $extension || !str_ends_with(strtolower($filename), '.'.strtolower($extension))) {
            return $filename;
        }

        return substr($filename, 0, -(strlen($extension) + 1));
    }

    public static function normalizeExtension(?string $extension): ?string
    {
        if (null === $extension) {
            return null;
        }

        $extension = trim(strtolower($extension));

        return $extension ?: null;
    }
}
