<?php

declare(strict_types=1);

namespace App\Tests\Unit\Rendition;

use Alchemy\RenditionFactory\DTO\FamilyEnum;
use Alchemy\RenditionFactory\FileFamilyGuesser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class FileFamilyGuesserTest extends TestCase
{
    /**
     * @return iterable<string, array{string, FamilyEnum}>
     */
    public static function getMimeTypes(): iterable
    {
        yield 'jpeg' => ['image/jpeg', FamilyEnum::Image];
        yield 'illustrator alias' => ['application/vnd.adobe.illustrator', FamilyEnum::Image];
        yield 'indesign' => ['application/x-indesign', FamilyEnum::Image];
        yield 'ico' => ['application/ico', FamilyEnum::Image];
        yield 'mp4' => ['video/mp4', FamilyEnum::Video];
        yield 'iso media' => ['application/mp4', FamilyEnum::Video];
        yield 'realmedia' => ['application/vnd.rn-realmedia', FamilyEnum::Video];
        yield 'mp3' => ['audio/mpeg', FamilyEnum::Audio];
        yield 'pdf alias' => ['application/x-pdf', FamilyEnum::Document];
        yield 'word alias' => ['application/vnd.ms-word', FamilyEnum::Document];
        yield 'excel alias' => ['application/x-msexcel', FamilyEnum::Document];
        yield 'ppt' => ['application/vnd.ms-powerpoint', FamilyEnum::Document];
        yield 'pptx' => ['application/vnd.openxmlformats-officedocument.presentationml.presentation', FamilyEnum::Document];
        yield 'odp' => ['application/vnd.oasis.opendocument.presentation', FamilyEnum::Document];
        yield 'csv' => ['text/csv', FamilyEnum::Document];
        yield 'markdown' => ['text/markdown', FamilyEnum::Document];
        yield 'with charset' => ['Text/Plain; charset=utf-8', FamilyEnum::Document];
        yield 'html' => ['text/html', FamilyEnum::Unknown];
        yield 'epub' => ['application/epub+zip', FamilyEnum::Unknown];
        yield 'macro-enabled' => ['application/vnd.ms-word.document.macroenabled.12', FamilyEnum::Unknown];
        yield 'tga, refused by the ImageMagick policy' => ['application/tga', FamilyEnum::Unknown];
        yield 'zip' => ['application/zip', FamilyEnum::Unknown];
    }

    #[DataProvider('getMimeTypes')]
    public function testFamilyFromMimeType(string $mimeType, FamilyEnum $expected): void
    {
        $this->assertSame($expected, new FileFamilyGuesser()->getFamilyFromMimeType($mimeType));
        $this->assertSame($expected, new FileFamilyGuesser()->getFamily('/dev/null', $mimeType));
    }

    public function testForcedFamiliesWin(): void
    {
        $guesser = new FileFamilyGuesser(' application/x-xfig(Image), text/html(document),image/gif(image),application/pdf(unknown),');

        $this->assertSame(FamilyEnum::Image, $guesser->getFamilyFromMimeType('application/x-xfig'));
        $this->assertSame(FamilyEnum::Document, $guesser->getFamilyFromMimeType('TEXT/HTML; charset=utf-8'));
        $this->assertSame(FamilyEnum::Unknown, $guesser->getFamilyFromMimeType('application/pdf'));
        // Forced: the file is not read to tell an animation
        $this->assertSame(FamilyEnum::Image, $guesser->getFamily('/nonexistent.gif', 'image/gif'));
        $this->assertSame(FamilyEnum::Video, $guesser->getFamilyFromMimeType('video/mp4'));
    }

    public function testNoForcedFamilies(): void
    {
        $this->assertSame(FamilyEnum::Unknown, new FileFamilyGuesser('')->getFamilyFromMimeType('text/html'));
        $this->assertSame(FamilyEnum::Unknown, new FileFamilyGuesser(null)->getFamilyFromMimeType('text/html'));
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function getInvalidForcedFamilies(): iterable
    {
        yield 'no family' => ['text/html', 'expected "mime/type(family)"'];
        yield 'wildcard' => ['text/*(document)', 'expected "mime/type(family)"'];
        yield 'unknown family' => ['text/html(page)', 'Invalid family "page" for the file type "text/html"'];
    }

    #[DataProvider('getInvalidForcedFamilies')]
    public function testInvalidForcedFamiliesAreRefused(string $value, string $message): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage($message);

        new FileFamilyGuesser($value);
    }
}
