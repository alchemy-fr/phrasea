<?php

declare(strict_types=1);

namespace App\Integration\Core\TextExtraction;

use Alchemy\StorageBundle\Util\FileUtil;

/**
 * The file types whose text is extracted: documents (embedded text, OCR of the scanned PDF
 * pages) and images (OCR).
 */
final class TextExtractionSupportedTypes
{
    final public const string PDF = 'application/pdf';

    private const array DOCUMENT_TYPES = [
        self::PDF,
        'application/msword',
        'application/vnd.ms-excel',
        'application/vnd.ms-powerpoint',
        'application/rtf',
        'text/rtf',
        'text/plain',
        'text/csv',
        'text/html',
    ];

    private const array DOCUMENT_TYPE_PATTERNS = [
        '#^application/vnd\.openxmlformats-officedocument\.#',
        '#^application/vnd\.ms-[a-z]+(\.[a-z]+)*\.macroenabled\.12$#',
        '#^application/vnd\.oasis\.opendocument\.#',
    ];

    public static function isDocument(?string $type): bool
    {
        $type = self::normalize($type);
        if (in_array($type, self::DOCUMENT_TYPES, true)) {
            return true;
        }

        foreach (self::DOCUMENT_TYPE_PATTERNS as $pattern) {
            if (1 === preg_match($pattern, $type)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A vector image has no pixels to read.
     */
    public static function isImage(?string $type): bool
    {
        $type = self::normalize($type);

        return FileUtil::isImageType($type) && 'image/svg+xml' !== $type;
    }

    public static function isPdf(?string $type): bool
    {
        return self::PDF === self::normalize($type);
    }

    private static function normalize(?string $type): string
    {
        // Parameters such as "; charset=utf-8" are not part of the type
        return strtolower(trim(explode(';', $type ?? '')[0]));
    }
}
