<?php

declare(strict_types=1);

namespace Alchemy\StorageBundle\Tests;

/**
 * Minimal heads of files of the allowed formats: libmagic only reads the first
 * bytes, these are enough for it to recognize the format (or its container).
 */
final class FormatSamples
{
    public const string PDF = "%PDF-1.4\n%\xe2\xe3\xcf\xd3\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    public const string JPEG = "\xff\xd8\xff\xe0\x00\x10JFIF\x00\x01\x01\x01\x00H\x00H\x00\x00\xff\xdb\x00C\x00";
    public const string TIFF = "II*\x00\x08\x00\x00\x00\x00\x00";
    public const string PSD = "8BPS\x00\x01\x00\x00\x00\x00\x00\x00\x00\x03\x00\x00\x00\x01\x00\x00\x00\x01\x00\x08\x00\x03";
    public const string SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"><rect width="1" height="1"/></svg>';
    public const string EPS = "%!PS-Adobe-3.0 EPSF-3.0\n%%BoundingBox: 0 0 10 10\n";
    /**
     * An EPS file with a TIFF or WMF preview starts with a DOS binary header.
     */
    public const string EPS_DOS = "\xC5\xD0\xD3\xC6\x20\x00\x00\x00\x10\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\xFF\xFF\x00\x00%!PS-Adobe-3.1 EPSF-3.0\n";
    /**
     * Illustrator files older than CS (version 8 here) are PostScript files.
     */
    public const string ILLUSTRATOR_PS = "%!PS-Adobe-3.0 \n%%Creator: Adobe Illustrator(R) 8.0\n%%AI8_CreatorVersion: 8\n";
    public const string EMF = "\x01\x00\x00\x00\x6C\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00\x00 EMF\x00\x00\x01\x00";
    public const string WMF = "\xD7\xCD\xC6\x9A\x00\x00\x00\x00\x00\x00\x10\x00\x10\x00\x60\x00\x00\x00\x00\x00\x01\x00\x09\x00\x00\x03\x22\x00\x00\x00\x01\x00\x09\x00\x00\x00\x00\x00";
    /**
     * Canon CR3 raw files are ISO base media files of the "crx " brand.
     */
    public const string CR3 = "\x00\x00\x00\x18ftypcrx \x00\x00\x00\x01crx isom\x00\x00\x5A\x20moov\x00\x00\x5A\x08uuid\x85\xC0\xB6\x87\x82\x0F\x11\xE0\x81\x11\xF4\xCE\x46\x2B\x6A\x48";
    public const string INDESIGN = "\x06\x06\xED\xF5\xD8\x1D\x46\xE5\xBD\x31\xEF\xE7\xFE\x74\xB7\x1DDOCUMENT\x01\x70\x0f\x00\x00\x05\x00\x00\x00";
    /**
     * After Effects projects are big-endian RIFF (RIFX) files.
     */
    public const string AFTER_EFFECTS = "RIFX\x00\x01\x00\x00Egg!LIST\x00\x00\x00\x10head";
    public const string HTML = "<!DOCTYPE html>\n<html><head><title>x</title></head><body></body></html>\n";
    public const string XML = "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<root><a>1</a></root>\n";
    public const string INCOPY = "<?xml version=\"1.0\" encoding=\"UTF-8\" standalone=\"yes\"?>\n<?aid style=\"50\" type=\"document\" readerVersion=\"6.0\" featureSet=\"513\" product=\"18.0(53)\" ?>\n<Document DOMVersion=\"18.0\" Self=\"d\"/>\n";
    public const string INDESIGN_SNIPPET = "<?xml version=\"1.0\" encoding=\"UTF-8\" standalone=\"yes\"?>\n<?aid style=\"50\" type=\"snippet\" readerVersion=\"6.0\" featureSet=\"513\" product=\"18.0(53)\" ?>\n<?aid SnippetType=\"PageItem\"?>\n<Document DOMVersion=\"18.0\" Self=\"d\"/>\n";
    /**
     * A web archive saved by a browser.
     */
    public const string MHT = "From: <Saved by Blink>\r\nSnapshot-Content-Location: https://example.com/\r\nSubject: Example\r\nDate: Fri, 27 Nov 2026 10:00:00 +0100\r\nMIME-Version: 1.0\r\nContent-Type: multipart/related;\r\n\ttype=\"text/html\";\r\n\tboundary=\"----MultipartBoundary--abc----\"\r\n\r\n\r\n------MultipartBoundary--abc----\r\nContent-Type: text/html\r\n\r\n<html></html>\r\n";
    /**
     * A web archive saved by Word, without message headers.
     */
    public const string MHT_WORD = "MIME-Version: 1.0\r\nContent-Type: multipart/related; boundary=\"----=_NextPart_01D0\"\r\n\r\nThis document is a Single File Web Page, also known as a Web Archive file.\r\n\r\n------=_NextPart_01D0\r\nContent-Type: text/html; charset=\"us-ascii\"\r\n\r\n<html></html>\r\n";
    public const string RTF = "{\\rtf1\\ansi\\deff0 {\\fonttbl {\\f0 Times;}} Hello}\n";
    public const string TEXT = "Hello world\nsecond line\n";
    public const string CSV = "a,b,c\n1,2,3\n4,5,6\n";

    public static function svgz(): string
    {
        return gzencode(self::SVG);
    }

    /**
     * Premiere projects are gzipped XML files.
     */
    public static function premiereProject(): string
    {
        return gzencode("<?xml version=\"1.0\" encoding=\"UTF-8\" ?>\n<PremiereData Version=\"3\"/>\n");
    }

    /**
     * An OOXML package: libmagic names it from the folder of its main part
     * (word/, xl/, ppt/), whatever its content type (template, macros…).
     */
    public static function ooxml(string $folder): string
    {
        return self::zip([
            '[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
            '_rels/.rels' => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>',
            $folder.'/main.xml' => '<x/>',
        ]);
    }

    /**
     * A package starting with an uncompressed "mimetype" entry (OpenDocument, IDML).
     */
    public static function mimetypePackage(string $mimeType): string
    {
        return self::zip(['mimetype' => $mimeType, 'content.xml' => '<x/>'], true);
    }

    /**
     * @param array<string, string> $entries
     */
    public static function zip(array $entries, bool $storeFirstEntry = false): string
    {
        $path = tempnam(sys_get_temp_dir(), 'fmt');
        try {
            $zip = new \ZipArchive();
            $zip->open($path, \ZipArchive::OVERWRITE);
            foreach ($entries as $name => $content) {
                $zip->addFromString($name, $content);
                if ($storeFirstEntry) {
                    $zip->setCompressionName($name, \ZipArchive::CM_STORE);
                    $storeFirstEntry = false;
                }
            }
            $zip->close();

            return (string) file_get_contents($path);
        } finally {
            unlink($path);
        }
    }
}
