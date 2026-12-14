<?php

declare(strict_types=1);

namespace App\Entity\Core;

use Alchemy\RenditionFactory\DTO\FamilyEnum;
use Alchemy\RenditionFactory\FileFamilyGuesser;

/**
 * Coarse family of a file, derived from its MIME type.
 *
 * Indexed as the `@family` built-in attribute so that assets can be searched
 * and faceted by kind of media, whatever the exact MIME type.
 */
enum FileFamilyEnum: string
{
    case Image = 'image';
    case Audio = 'audio';
    case Video = 'video';
    case Document = 'document';
    case Other = 'other';

    /**
     * The family of the renditions, from FileFamilyGuesser (FILE_TYPE_FAMILIES included); text and
     * EPUB files are documents even though no rendition is built from some of them (HTML, XML…).
     */
    public static function fromMimeType(?string $mimeType): self
    {
        if (null === $mimeType || '' === $mimeType) {
            return self::Other;
        }

        $mimeType = strtolower(trim(explode(';', $mimeType, 2)[0]));
        if (str_starts_with($mimeType, 'text/') || 'application/epub+zip' === $mimeType) {
            return self::Document;
        }

        return match (FileFamilyGuesser::getDefault()->getFamilyFromMimeType($mimeType)) {
            FamilyEnum::Image, FamilyEnum::Animation => self::Image,
            FamilyEnum::Video => self::Video,
            FamilyEnum::Audio => self::Audio,
            FamilyEnum::Document => self::Document,
            FamilyEnum::Unknown => self::Other,
        };
    }

    /**
     * @return string[]
     */
    public static function values(): array
    {
        return array_map(fn (self $family): string => $family->value, self::cases());
    }
}
