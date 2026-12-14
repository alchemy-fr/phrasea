<?php

namespace Alchemy\RenditionFactory;

use Alchemy\RenditionFactory\DTO\FamilyEnum;
use Symfony\Component\DependencyInjection\Attribute\Autoconfigure;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

// Public: the bundle hands it to the static callers at boot (getDefault())
#[Autoconfigure(public: true)]
final class FileFamilyGuesser
{
    /**
     * Types whose family their prefix (image/, video/, audio/) does not tell. The document
     * types are those document_to_pdf converts: HTML, XML or EPUB stay unknown.
     */
    private const array FAMILY_BY_TYPE = [
        'application/pdf' => FamilyEnum::Document,
        'application/x-pdf' => FamilyEnum::Document,
        'application/acrobat' => FamilyEnum::Document,
        'application/nappdf' => FamilyEnum::Document,
        'application/rtf' => FamilyEnum::Document,
        'application/msword' => FamilyEnum::Document,
        'application/vnd.ms-word' => FamilyEnum::Document,
        'application/x-msword' => FamilyEnum::Document,
        'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => FamilyEnum::Document,
        'application/vnd.ms-excel' => FamilyEnum::Document,
        'application/msexcel' => FamilyEnum::Document,
        'application/x-msexcel' => FamilyEnum::Document,
        'application/csv' => FamilyEnum::Document,
        'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => FamilyEnum::Document,
        'application/vnd.ms-powerpoint' => FamilyEnum::Document,
        'application/vnd.openxmlformats-officedocument.presentationml.presentation' => FamilyEnum::Document,
        'application/vnd.oasis.opendocument.text' => FamilyEnum::Document,
        'application/vnd.oasis.opendocument.spreadsheet' => FamilyEnum::Document,
        'application/vnd.oasis.opendocument.presentation' => FamilyEnum::Document,
        'text/plain' => FamilyEnum::Document,
        'text/rtf' => FamilyEnum::Document,
        'text/csv' => FamilyEnum::Document,
        'text/x-csv' => FamilyEnum::Document,
        'text/x-comma-separated-values' => FamilyEnum::Document,
        'text/tab-separated-values' => FamilyEnum::Document,
        'text/markdown' => FamilyEnum::Document,
        'text/x-markdown' => FamilyEnum::Document,

        'application/mxf' => FamilyEnum::Video,
        'application/ogg' => FamilyEnum::Video,
        'application/mp4' => FamilyEnum::Video,
        'application/vnd.rn-realmedia' => FamilyEnum::Video,

        'application/postscript' => FamilyEnum::Image,
        'application/x-photoshop' => FamilyEnum::Image,
        'application/photoshop' => FamilyEnum::Image,
        'application/psd' => FamilyEnum::Image,
        'application/vnd.3gpp.pic-bw-small' => FamilyEnum::Image,
        'application/illustrator' => FamilyEnum::Image,
        'application/vnd.adobe.illustrator' => FamilyEnum::Image,
        'application/ico' => FamilyEnum::Image,
        // Rendered from its embedded preview (extract_embedded_preview)
        'application/x-indesign' => FamilyEnum::Image,
    ];

    private static ?self $default = null;

    /**
     * @var array<string, FamilyEnum> by type, before FAMILY_BY_TYPE and the prefixes
     */
    private readonly array $forcedFamilies;

    /**
     * @param string|null $forcedFamilies "mime/type(family),…" (FILE_TYPE_FAMILIES), the family being
     *                                    one of FamilyEnum ("unknown" builds no rendition from the type)
     */
    public function __construct(
        #[Autowire(env: 'default::FILE_TYPE_FAMILIES')]
        ?string $forcedFamilies = null,
    ) {
        $this->forcedFamilies = self::parseForcedFamilies($forcedFamilies ?? '');
    }

    /**
     * The guesser of the static callers (entities, enums), set at boot by the bundle.
     */
    public static function setDefault(self $default): void
    {
        self::$default = $default;
    }

    public static function getDefault(): self
    {
        return self::$default ??= new self();
    }

    public function getFamily(string $src, string $mimeType): FamilyEnum
    {
        $normalized = self::normalize($mimeType);
        if (isset($this->forcedFamilies[$normalized])) {
            return $this->forcedFamilies[$normalized];
        }

        $family = $this->getFamilyFromMimeType($normalized);
        if (FamilyEnum::Image !== $family) {
            return $family;
        }

        return match ($normalized) {
            'image/svg+xml' => str_contains(file_get_contents($src), '<animate') ? FamilyEnum::Animation : FamilyEnum::Image,
            'image/gif' => $this->isAnimatedGif($src) ? FamilyEnum::Animation : FamilyEnum::Image,
            'image/webp' => $this->isWebpAnimated($src) ? FamilyEnum::Animation : FamilyEnum::Image,
            default => FamilyEnum::Image,
        };
    }

    /**
     * The family told by the type alone, without reading the file: an animated image is an image,
     * unless its type is forced to "animation".
     */
    public function getFamilyFromMimeType(string $mimeType): FamilyEnum
    {
        $mimeType = self::normalize($mimeType);

        return $this->forcedFamilies[$mimeType] ?? match (true) {
            str_starts_with($mimeType, 'image/') => FamilyEnum::Image,
            str_starts_with($mimeType, 'video/') => FamilyEnum::Video,
            str_starts_with($mimeType, 'audio/') => FamilyEnum::Audio,
            default => self::FAMILY_BY_TYPE[$mimeType] ?? FamilyEnum::Unknown,
        };
    }

    /**
     * @return array<string, FamilyEnum>
     */
    private static function parseForcedFamilies(string $value): array
    {
        $families = [];
        foreach (explode(',', $value) as $entry) {
            $entry = trim($entry);
            if ('' === $entry) {
                continue;
            }
            if (1 !== preg_match('#^([\w.+-]+/[\w.+-]+)\s*\(\s*(\w+)\s*\)$#', $entry, $matches)) {
                throw new \InvalidArgumentException(sprintf('Invalid file type family "%s": expected "mime/type(family)", e.g. "application/x-indesign(image)"', $entry));
            }

            $family = FamilyEnum::tryFrom(strtolower($matches[2]));
            if (null === $family) {
                throw new \InvalidArgumentException(sprintf('Invalid family "%s" for the file type "%s": expected one of %s', $matches[2], $matches[1], implode(', ', array_map(static fn (FamilyEnum $f): string => $f->value, FamilyEnum::cases()))));
            }

            $families[strtolower($matches[1])] = $family;
        }

        return $families;
    }

    private static function normalize(string $mimeType): string
    {
        return strtolower(trim(explode(';', $mimeType, 2)[0]));
    }

    private function isAnimatedGif(string $src): bool
    {
        if (!($fh = @fopen($src, 'rb'))) {
            return false;
        }
        $count = 0;

        while (!feof($fh) && $count < 2) {
            $chunk = fread($fh, 1024 * 100); // read 100kb at a time
            $count += preg_match_all('#\x00\x21\xF9\x04.{4}\x00[\x2C\x21]#s', $chunk);
        }

        fclose($fh);

        return $count > 1;
    }

    private function isWebpAnimated(string $src): bool
    {
        $result = false;
        $fh = fopen($src, 'rb');
        fseek($fh, 12);
        if ('VP8X' === fread($fh, 4)) {
            fseek($fh, 16);
            $myByte = fread($fh, 1);
            $result = (bool) ((ord($myByte) >> 1) & 1);
        }
        fclose($fh);

        return $result;
    }
}
