<?php

declare(strict_types=1);

namespace Alchemy\StorageBundle\Tests;

use Alchemy\StorageBundle\Upload\ContentTypeDetector;
use Alchemy\StorageBundle\Upload\ContentTypeMismatchException;
use Alchemy\StorageBundle\Upload\ForbiddenContentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

class ContentTypeDetectorTest extends TestCase
{
    private const string PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\xdac\xf8\xcf\xc0\xf0\x1f\x00\x05\x00\x01\xff\x89\x99=\x1d\x00\x00\x00\x00IEND\xaeB`\x82";
    private const string JPEG = "\xff\xd8\xff\xe0\x00\x10JFIF\x00\x01\x01\x01\x00H\x00H\x00\x00\xff\xdb\x00C\x00";
    private const string PDF = "%PDF-1.4\n%\xe2\xe3\xcf\xd3\n1 0 obj\n<< /Type /Catalog >>\nendobj\ntrailer\n<< /Root 1 0 R >>\n%%EOF\n";
    private const string MP4 = "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42isom\x00\x00\x00\x08free";
    private const string SVG = '<svg xmlns="http://www.w3.org/2000/svg" width="1" height="1"><rect width="1" height="1"/></svg>';
    private const string HTML = '<!DOCTYPE html><html><head><title>x</title></head><body><script>alert(1)</script></body></html>';

    private ContentTypeDetector $detector;

    protected function setUp(): void
    {
        $this->detector = new ContentTypeDetector();
    }

    #[DataProvider('getContents')]
    public function testDetectFromBuffer(string $content, string $expectedType): void
    {
        $this->assertSame($expectedType, $this->detector->detectFromBuffer($content));
    }

    public static function getContents(): array
    {
        return [
            'png' => [self::PNG, 'image/png'],
            'jpeg' => [self::JPEG, 'image/jpeg'],
            'pdf' => [self::PDF, 'application/pdf'],
            'mp4' => [self::MP4, 'video/mp4'],
            'svg' => [self::SVG, 'image/svg+xml'],
            'svg with an XML declaration' => ['<?xml version="1.0" encoding="UTF-8"?>'."\n".self::SVG, 'image/svg+xml'],
            'html' => [self::HTML, 'text/html'],
            'text' => ["Hello world\nsecond line\n", 'text/plain'],
            'empty' => ['', 'application/x-empty'],
            'eps' => [FormatSamples::EPS, 'application/postscript'],
            'eps with a preview' => [FormatSamples::EPS_DOS, 'image/x-eps'],
            'tiff' => [FormatSamples::TIFF, 'image/tiff'],
            'psd' => [FormatSamples::PSD, 'image/vnd.adobe.photoshop'],
            'rtf' => [FormatSamples::RTF, 'text/rtf'],
            'csv' => [FormatSamples::CSV, 'text/csv'],
            'xml' => [FormatSamples::XML, 'text/xml'],
            'mht' => [FormatSamples::MHT, 'message/rfc822'],
            'mht saved by Word' => [FormatSamples::MHT_WORD, 'text/plain'],
            'gzip (svgz, prproj)' => [FormatSamples::svgz(), 'application/gzip'],
            'emf' => [FormatSamples::EMF, 'application/octet-stream'],
            'wmf' => [FormatSamples::WMF, 'application/octet-stream'],
            'cr3' => [FormatSamples::CR3, 'application/octet-stream'],
            'indesign' => [FormatSamples::INDESIGN, 'application/octet-stream'],
            'after effects' => [FormatSamples::AFTER_EFFECTS, 'application/octet-stream'],
        ];
    }

    /**
     * Each format of the default allowed types (ALLOWED_FILE_TYPES of the .env file)
     * that libmagic names otherwise than by its usual type, sent with its usual
     * type and without type: the content is consistent with the declared type,
     * and the type to store is the one of the format, not of its container.
     */
    #[DataProvider('getFormats')]
    public function testFormat(string $head, ?string $declaredType, string $filename, string $expectedDetectedType, string $expectedType): void
    {
        $detectedType = $this->detector->checkBuffer($head, $declaredType);

        $this->assertSame($expectedDetectedType, $detectedType);
        $this->assertSame($expectedType, $this->detector->resolveType($declaredType, $detectedType, $filename));
    }

    public static function getFormats(): iterable
    {
        $word = FormatSamples::ooxml('word');
        $excel = FormatSamples::ooxml('xl');
        $powerPoint = FormatSamples::ooxml('ppt');
        $docx = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
        $xlsx = 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
        $pptx = 'application/vnd.openxmlformats-officedocument.presentationml.presentation';

        $formats = [
            // [head, filename, usual declared type, detected type, type to store]
            [$word, 'a.docm', 'application/vnd.ms-word.document.macroEnabled.12', $docx, 'application/vnd.ms-word.document.macroenabled.12'],
            [$word, 'a.dotm', 'application/vnd.ms-word.template.macroEnabled.12', $docx, 'application/vnd.ms-word.template.macroenabled.12'],
            [$word, 'a.dotx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.template', $docx, 'application/vnd.openxmlformats-officedocument.wordprocessingml.template'],
            [$excel, 'a.xlsm', 'application/vnd.ms-excel.sheet.macroEnabled.12', $xlsx, 'application/vnd.ms-excel.sheet.macroenabled.12'],
            [$excel, 'a.xlsb', 'application/vnd.ms-excel.sheet.binary.macroEnabled.12', $xlsx, 'application/vnd.ms-excel.sheet.binary.macroenabled.12'],
            [$excel, 'a.xltm', 'application/vnd.ms-excel.template.macroEnabled.12', $xlsx, 'application/vnd.ms-excel.template.macroenabled.12'],
            [$excel, 'a.xlam', 'application/vnd.ms-excel.addin.macroEnabled.12', $xlsx, 'application/vnd.ms-excel.addin.macroenabled.12'],
            [$excel, 'a.xltx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.template', $xlsx, 'application/vnd.openxmlformats-officedocument.spreadsheetml.template'],
            [$powerPoint, 'a.pptm', 'application/vnd.ms-powerpoint.presentation.macroEnabled.12', $pptx, 'application/vnd.ms-powerpoint.presentation.macroenabled.12'],
            [$powerPoint, 'a.potm', 'application/vnd.ms-powerpoint.template.macroEnabled.12', $pptx, 'application/vnd.ms-powerpoint.template.macroenabled.12'],
            [$powerPoint, 'a.ppsm', 'application/vnd.ms-powerpoint.slideshow.macroEnabled.12', $pptx, 'application/vnd.ms-powerpoint.slideshow.macroenabled.12'],
            [$powerPoint, 'a.ppam', 'application/vnd.ms-powerpoint.addin.macroEnabled.12', $pptx, 'application/vnd.ms-powerpoint.addin.macroenabled.12'],
            [$powerPoint, 'a.potx', 'application/vnd.openxmlformats-officedocument.presentationml.template', $pptx, 'application/vnd.openxmlformats-officedocument.presentationml.template'],
            [$powerPoint, 'a.ppsx', 'application/vnd.openxmlformats-officedocument.presentationml.slideshow', $pptx, 'application/vnd.openxmlformats-officedocument.presentationml.slideshow'],
            [FormatSamples::mimetypePackage('application/vnd.oasis.opendocument.spreadsheet'), 'a.ods', 'application/vnd.oasis.opendocument.spreadsheet', 'application/vnd.oasis.opendocument.spreadsheet', 'application/vnd.oasis.opendocument.spreadsheet'],
            [FormatSamples::mimetypePackage('application/vnd.adobe.indesign-idml-package'), 'a.idml', 'application/vnd.adobe.indesign-idml-package', 'application/zip', 'application/vnd.adobe.indesign-idml-package'],
            [FormatSamples::INCOPY, 'a.icml', 'application/vnd.adobe.incopy-icml', 'text/xml', 'application/vnd.adobe.incopy-icml'],
            [FormatSamples::INDESIGN_SNIPPET, 'a.idms', 'application/vnd.adobe.indesign-idms', 'text/xml', 'application/vnd.adobe.indesign-idms'],
            [FormatSamples::INDESIGN, 'a.indd', 'application/x-indesign', 'application/octet-stream', 'application/x-indesign'],
            [FormatSamples::INDESIGN, 'a.indt', 'application/x-indesign', 'application/octet-stream', 'application/x-indesign'],
            [FormatSamples::premiereProject(), 'a.prproj', 'application/vnd.adobe.premiere-project', 'application/gzip', 'application/vnd.adobe.premiere-project'],
            [FormatSamples::AFTER_EFFECTS, 'a.aep', 'application/vnd.adobe.aftereffects.project', 'application/octet-stream', 'application/vnd.adobe.aftereffects.project'],
            [FormatSamples::PDF, 'a.ai', 'application/illustrator', 'application/pdf', 'application/illustrator'],
            [FormatSamples::PDF, 'a.ait', 'application/illustrator', 'application/pdf', 'application/illustrator'],
            [FormatSamples::svgz(), 'a.svgz', 'image/svg+xml', 'application/gzip', 'image/svg+xml'],
            [FormatSamples::MHT, 'a.mht', 'application/x-mimearchive', 'message/rfc822', 'application/x-mimearchive'],
            [FormatSamples::MHT, 'a.mhtml', 'application/x-mimearchive', 'message/rfc822', 'application/x-mimearchive'],
            [FormatSamples::MHT_WORD, 'saved-by-word.mht', 'application/x-mimearchive', 'text/plain', 'application/x-mimearchive'],
            [FormatSamples::EMF, 'a.emf', 'application/emf', 'application/octet-stream', 'application/emf'],
            [FormatSamples::WMF, 'a.wmf', 'application/wmf', 'application/octet-stream', 'application/wmf'],
            [FormatSamples::CR3, 'a.cr3', 'image/x-canon-cr3', 'application/octet-stream', 'image/x-canon-cr3'],
            [FormatSamples::EPS, 'a.epsf', 'image/x-eps', 'application/postscript', 'application/postscript'],
            [FormatSamples::EPS, 'a.epsi', 'image/x-eps', 'application/postscript', 'application/postscript'],
            [FormatSamples::XML, 'a.xml', 'application/xml', 'text/xml', 'text/xml'],
            [FormatSamples::RTF, 'a.rtf', 'application/rtf', 'text/rtf', 'text/rtf'],
        ];

        foreach ($formats as [$head, $filename, $declaredType, $detectedType, $type]) {
            yield $filename.' as '.$declaredType => [$head, $declaredType, $filename, $detectedType, $type];
            yield $filename.' without type' => [$head, null, $filename, $detectedType, $type];
        }
    }

    /**
     * @param string|null $expectedType defaults to $declaredType
     */
    #[DataProvider('getOtherDeclaredTypes')]
    public function testFormatDeclaredWithAnotherType(string $head, string $declaredType, string $filename, ?string $expectedType = null): void
    {
        $detectedType = $this->detector->checkBuffer($head, $declaredType);

        $this->assertSame($expectedType ?? $declaredType, $this->detector->resolveType($declaredType, $detectedType, $filename));
    }

    public static function getOtherDeclaredTypes(): array
    {
        return [
            // Windows
            'mht as a message' => [FormatSamples::MHT, 'message/rfc822', 'a.mht', 'application/x-mimearchive'],
            'mht saved by Word as a message' => [FormatSamples::MHT_WORD, 'message/rfc822', 'a.mht', 'application/x-mimearchive'],
            'emf' => [FormatSamples::EMF, 'image/x-emf', 'a.emf'],
            'wmf' => [FormatSamples::WMF, 'image/x-wmf', 'a.wmf'],
            'emf as an image' => [FormatSamples::EMF, 'image/emf', 'a.emf'],
            'wmf as an image' => [FormatSamples::WMF, 'image/wmf', 'a.wmf'],
            'emf as an application' => [FormatSamples::EMF, 'application/x-msmetafile', 'a.emf'],
            'csv opened by Excel' => [FormatSamples::CSV, 'application/vnd.ms-excel', 'a.csv', 'text/csv'],
            // Linux
            'svgz' => [FormatSamples::svgz(), 'image/svg+xml-compressed', 'a.svgz'],
            'idml sent as a zip' => [FormatSamples::mimetypePackage('application/vnd.adobe.indesign-idml-package'), 'application/zip', 'a.idml', 'application/vnd.adobe.indesign-idml-package'],
            'icml sent as xml' => [FormatSamples::INCOPY, 'text/xml', 'a.icml', 'application/vnd.adobe.incopy-icml'],
            'indd sent as binary' => [FormatSamples::INDESIGN, 'application/octet-stream', 'a.indd', 'application/x-indesign'],
            'ai sent as a pdf' => [FormatSamples::PDF, 'application/pdf', 'a.ai', 'application/illustrator'],
            'ai older than CS' => [FormatSamples::ILLUSTRATOR_PS, 'application/illustrator', 'a.ai'],
            'ai with the IANA type' => [FormatSamples::PDF, 'application/vnd.adobe.illustrator', 'a.ai'],
            'eps with a preview, as postscript' => [FormatSamples::EPS_DOS, 'application/postscript', 'a.eps', 'image/x-eps'],
            'html as xhtml' => [FormatSamples::HTML, 'application/xhtml+xml', 'a.html', 'text/html'],
        ];
    }

    public function testDetectFromPathReadsTheHeadOnly(): void
    {
        $path = $this->createTempFile(self::PNG.str_repeat("\x00", ContentTypeDetector::HEAD_SIZE * 2));
        try {
            $this->assertSame('image/png', $this->detector->detectFromPath($path));
        } finally {
            unlink($path);
        }
    }

    public function testDetectOfficeDocuments(): void
    {
        if (!class_exists(\ZipArchive::class)) {
            $this->markTestSkipped('zip extension required');
        }

        $docx = $this->createZip([
            '[Content_Types].xml' => '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"/>',
            '_rels/.rels' => '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"/>',
            'word/document.xml' => '<?xml version="1.0"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"/>',
        ]);
        $zip = $this->createZip(['foo.txt' => 'foo']);

        try {
            $declared = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
            $this->assertSame($declared, $this->detector->checkFile($docx, $declared));
            $this->assertSame('application/zip', $this->detector->detectFromPath($zip));
            // Office documents not recognized by libmagic are seen as their zip container
            $this->assertSame('application/zip', $this->detector->checkFile($zip, $declared));
        } finally {
            unlink($docx);
            unlink($zip);
        }
    }

    /**
     * What libmagic (PHP 8.5 bundled one, Alpine 3.24 image) returns for files
     * of each allowed type, generated by ImageMagick, ffmpeg and LibreOffice.
     * The declared types are the ones browsers or Symfony MIME give for the extension.
     */
    #[DataProvider('getMeasuredTypes')]
    public function testMeasuredTypesAreConsistent(string $extension, string $declaredType, string $detectedType): void
    {
        $this->assertTrue($this->detector->isConsistent($declaredType, $detectedType), sprintf('.%s declared "%s", detected "%s"', $extension, $declaredType, $detectedType));
    }

    public static function getMeasuredTypes(): array
    {
        return [
            ['jpg', 'image/jpeg', 'image/jpeg'],
            ['jpg', 'image/pjpeg', 'image/jpeg'],
            ['bmp', 'image/bmp', 'image/bmp'],
            ['bmp', 'image/x-ms-bmp', 'image/bmp'],
            ['tif', 'image/tiff', 'image/tiff'],
            ['gif', 'image/gif', 'image/gif'],
            ['png', 'image/png', 'image/png'],
            ['png', 'image/apng', 'image/png'],
            ['heic', 'image/heic', 'image/heic'],
            ['heic', 'image/heif', 'image/heic'],
            ['webp', 'image/webp', 'image/webp'],
            ['avif', 'image/avif', 'image/avif'],
            ['svg', 'image/svg+xml', 'image/svg+xml'],
            ['psd', 'image/vnd.adobe.photoshop', 'image/vnd.adobe.photoshop'],
            ['psd', 'application/x-photoshop', 'image/vnd.adobe.photoshop'],
            ['psd', 'application/photoshop', 'image/vnd.adobe.photoshop'],
            ['psb', 'application/vnd.3gpp.pic-bw-small', 'image/vnd.adobe.photoshop'],
            ['eps', 'application/postscript', 'application/postscript'],
            ['ai', 'application/illustrator', 'application/pdf'],
            ['pdf', 'application/pdf', 'application/pdf'],
            ['pdf', 'application/x-pdf', 'application/pdf'],
            ['pdf', 'image/pdf', 'application/pdf'],
            ['doc', 'application/msword', 'application/msword'],
            ['doc', 'application/msword', 'application/cdfv2'],
            ['doc', 'application/msword', 'application/x-ole-storage'],
            ['docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            ['docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip'],
            ['xls', 'application/vnd.ms-excel', 'application/vnd.ms-excel'],
            ['xls', 'application/vnd.ms-excel', 'application/vnd.ms-office'],
            ['xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            ['odt', 'application/vnd.oasis.opendocument.text', 'application/vnd.oasis.opendocument.text'],
            ['odt', 'application/vnd.oasis.opendocument.text', 'application/zip'],
            ['ods', 'application/vnd.oasis.opendocument.spreadsheet', 'application/vnd.oasis.opendocument.spreadsheet'],
            ['rtf', 'application/rtf', 'text/rtf'],
            ['txt', 'text/plain', 'text/plain'],
            ['csv', 'text/csv', 'text/csv'],
            ['csv', 'text/csv', 'text/plain'],
            ['csv', 'application/csv', 'text/csv'],
            ['mpg', 'video/mpeg', 'video/mpeg'],
            ['mov', 'video/quicktime', 'video/quicktime'],
            ['avi', 'video/x-msvideo', 'video/x-msvideo'],
            ['avi', 'video/avi', 'video/x-msvideo'],
            ['mp4', 'video/mp4', 'video/mp4'],
            ['mp4', 'application/mp4', 'video/mp4'],
            ['mp4 (audio only)', 'audio/mp4', 'video/mp4'],
            ['m4v', 'video/x-m4v', 'video/x-m4v'],
            ['m4v', 'video/mp4', 'video/x-m4v'],
            ['mkv', 'video/x-matroska', 'video/x-matroska'],
            ['mkv', 'video/matroska', 'video/x-matroska'],
            ['webm', 'video/webm', 'video/webm'],
            ['ogv', 'video/ogg', 'video/ogg'],
            ['mxf', 'application/mxf', 'application/mxf'],
            ['ts', 'video/mp2t', 'video/mp2t'],
            ['hevc', 'video/hevc', 'application/octet-stream'],
            ['h264', 'video/h264', 'application/octet-stream'],
            ['mp3', 'audio/mpeg', 'audio/mpeg'],
            ['mp3', 'audio/mp3', 'audio/mpeg'],
            ['mp2', 'audio/mp2', 'audio/mpeg'],
            ['mp2', 'video/mpeg', 'audio/mpeg'],
            ['m4a', 'audio/x-m4a', 'audio/x-m4a'],
            ['m4a', 'audio/mp4', 'audio/x-m4a'],
            ['aac', 'audio/aac', 'audio/x-hx-aac-adts'],
            ['aiff', 'audio/x-aiff', 'audio/x-aiff'],
            ['wav', 'audio/wav', 'audio/x-wav'],
            ['ogg', 'audio/ogg', 'audio/ogg'],
            ['ogg', 'video/ogg', 'audio/ogg'],
            ['flac', 'audio/flac', 'audio/flac'],
            ['wma', 'audio/x-ms-wma', 'video/x-ms-asf'],
            ['wma', 'video/x-ms-asf', 'video/x-ms-asf'],
            ['wmv', 'video/x-ms-wmv', 'video/x-ms-asf'],
            ['indd', 'application/x-indesign', 'application/octet-stream'],
            ['zip', 'application/zip', 'application/zip'],
            ['json', 'application/json', 'application/json'],
            ['json longer than the head', 'application/json', 'text/plain'],
            ['ndjson', 'application/x-ndjson', 'application/x-ndjson'],
            ['dng', 'image/x-adobe-dng', 'image/tiff'],
            ['cr3', 'image/x-canon-cr3', 'application/octet-stream'],
        ];
    }

    /**
     * Legacy Office formats are OLE files, which libmagic names after the
     * application when it reads it from the summary, or after the container.
     */
    #[DataProvider('getLegacyOfficeTypes')]
    public function testLegacyOfficeFormatInItsOleContainer(string $filename, string $declaredType, string $detectedType): void
    {
        $this->assertTrue($this->detector->isConsistent($declaredType, $detectedType));
        $this->assertSame($declaredType, $this->detector->resolveType($declaredType, $detectedType, $filename));
        $this->assertSame($declaredType, $this->detector->resolveType(null, $detectedType, $filename));
    }

    public static function getLegacyOfficeTypes(): array
    {
        return [
            ['a.dot', 'application/msword', 'application/cdfv2'],
            ['a.xlt', 'application/vnd.ms-excel', 'application/x-ole-storage'],
            ['a.xlw', 'application/vnd.ms-excel', 'application/vnd.ms-office'],
            ['a.pot', 'application/vnd.ms-powerpoint', 'application/cdfv2'],
            ['a.pps', 'application/vnd.ms-powerpoint', 'application/cdfv2'],
            ['a.ppa', 'application/vnd.ms-powerpoint', 'application/x-ole-storage'],
            ['a.wps', 'application/vnd.ms-works', 'application/cdfv2'],
        ];
    }

    #[DataProvider('getInconsistentTypes')]
    public function testInconsistentTypes(string $declaredType, string $detectedType): void
    {
        $this->assertFalse($this->detector->isConsistent($declaredType, $detectedType));
    }

    public static function getInconsistentTypes(): array
    {
        return [
            'jpeg declared as a video' => ['video/mp4', 'image/jpeg'],
            'html declared as an image' => ['image/jpeg', 'text/html'],
            'html declared as a svg' => ['image/svg+xml', 'text/html'],
            'html declared as text' => ['text/plain', 'text/html'],
            'html declared as a pdf' => ['application/pdf', 'text/html'],
            'video declared as an image' => ['image/png', 'video/mp4'],
            'pdf declared as an image' => ['image/jpeg', 'application/pdf'],
            'unknown content declared as an image' => ['image/png', 'application/octet-stream'],
            'unknown content declared as a video' => ['video/mp4', 'application/octet-stream'],
            'unknown content declared as a document' => ['application/pdf', 'application/octet-stream'],
            'zip declared as an image' => ['image/jpeg', 'application/zip'],
            'zip declared as a legacy office document' => ['application/msword', 'application/zip'],
            'xml declared as an image' => ['image/png', 'text/xml'],
            'empty file declared as an image' => ['image/png', 'application/x-empty'],
            'gzip declared as an image' => ['image/png', 'application/gzip'],
            'zip declared as a svg' => ['image/svg+xml', 'application/zip'],
            'unknown content declared as a tiff' => ['image/tiff', 'application/octet-stream'],
            'unknown content declared as an Office document with macros' => ['application/vnd.ms-word.document.macroenabled.12', 'application/octet-stream'],
            'html declared as a spreadsheet with macros' => ['application/vnd.ms-excel.sheet.macroenabled.12', 'text/html'],
            'invalid detected type' => ['image/png', 'png'],
        ];
    }

    #[DataProvider('getUndeclaredTypes')]
    public function testUndeclaredTypeIsConsistentWithAnyContent(?string $declaredType): void
    {
        $this->assertTrue($this->detector->isConsistent($declaredType, 'text/html'));
    }

    public static function getUndeclaredTypes(): array
    {
        return [
            [null],
            [''],
            ['application/octet-stream'],
            ['Application/Octet-Stream; charset=binary'],
        ];
    }

    public function testCheckReturnsTheDetectedType(): void
    {
        $this->assertSame('image/png', $this->detector->checkBuffer(self::PNG, 'IMAGE/JPEG; charset=binary'));
    }

    public function testCheckRefusesAnInconsistentContent(): void
    {
        $path = $this->createTempFile(self::HTML);
        try {
            $this->expectException(ContentTypeMismatchException::class);
            $this->expectExceptionMessage('Declared type "image/jpeg", content is "text/html"');
            $this->detector->checkFile($path, 'image/jpeg');
        } finally {
            unlink($path);
        }
    }

    #[DataProvider('getForbiddenContents')]
    public function testForbiddenContentIsRefusedWhateverTheDeclaredType(string $content, string $expectedMessage): void
    {
        $this->expectException(ForbiddenContentException::class);
        $this->expectExceptionMessage($expectedMessage);

        $this->detector->checkBuffer($content, 'application/octet-stream');
    }

    public static function getForbiddenContents(): array
    {
        return [
            'hls playlist' => ["#EXTM3U\n#EXT-X-VERSION:3\n#EXTINF:10,\nhttp://example.com/a.ts\n", 'HLS playlist'],
            'hls playlist after a BOM and spaces' => ["\xEF\xBB\xBF \n\t#EXTM3U\n", 'HLS playlist'],
            'hls playlist, lower case' => ["#extm3u\n", 'HLS playlist'],
            'ffconcat script' => ["ffconcat version 1.0\nfile /etc/passwd\n", 'ffconcat script'],
            'ffconcat script after a BOM' => ["\xEF\xBB\xBFffconcat  version 1.0\n", 'ffconcat script'],
        ];
    }

    public function testForbiddenContentIsRefusedFromPath(): void
    {
        $path = $this->createTempFile("#EXTM3U\n");
        try {
            $this->expectException(ForbiddenContentException::class);
            $this->detector->checkFile($path, 'video/mp4');
        } finally {
            unlink($path);
        }
    }

    public function testPlaylistMarkerAfterTheStartIsNotForbidden(): void
    {
        $this->assertSame('text/plain', $this->detector->detectFromBuffer("Some notes\n#EXTM3U\n"));
    }

    #[DataProvider('getResolvedTypes')]
    public function testResolveType(?string $declaredType, string $detectedType, ?string $filename, string $expectedType): void
    {
        $this->assertSame($expectedType, $this->detector->resolveType($declaredType, $detectedType, $filename));
    }

    public static function getResolvedTypes(): array
    {
        return [
            'more precise detected type' => ['image/jpeg', 'image/png', null, 'image/png'],
            'nothing declared' => [null, 'text/html', null, 'text/html'],
            'opaque binary declared' => ['application/octet-stream', 'image/png', null, 'image/png'],
            'unknown content' => ['application/x-indesign', 'application/octet-stream', null, 'application/x-indesign'],
            'container' => ['application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'application/zip', null, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            'nothing known' => [null, 'application/octet-stream', null, 'application/octet-stream'],
            'csv seen as text' => ['text/csv', 'text/plain', null, 'text/csv'],
            'json cut by the head' => ['application/json', 'text/plain', null, 'application/json'],
            'ndjson cut by the head' => ['application/x-ndjson', 'text/plain', null, 'application/x-ndjson'],
            'camera raw seen as its tiff container' => ['image/x-adobe-dng', 'image/tiff', null, 'image/x-adobe-dng'],
            'tiff declared as a jpeg' => ['image/jpeg', 'image/tiff', null, 'image/tiff'],
            'wma declared, asf detected' => ['audio/x-ms-wma', 'video/x-ms-asf', null, 'audio/x-ms-wma'],
            'wmv declared, asf detected' => ['video/x-ms-wmv', 'video/x-ms-asf', null, 'video/x-ms-wmv'],
            'asf declared for a .wma' => ['video/x-ms-asf', 'video/x-ms-asf', 'song.wma', 'audio/x-ms-wma'],
            'nothing declared for a .wma' => [null, 'video/x-ms-asf', 'song.wma', 'audio/x-ms-wma'],
            'opaque binary declared for a .wma' => ['application/octet-stream', 'video/x-ms-asf', 'song.WMA', 'audio/x-ms-wma'],
            'nothing declared for a .wmv' => [null, 'video/x-ms-asf', 'clip.wmv', 'video/x-ms-wmv'],
            'real .asf' => [null, 'video/x-ms-asf', 'clip.asf', 'video/x-ms-asf'],
            'asf without file name' => [null, 'video/x-ms-asf', null, 'video/x-ms-asf'],
            'asf with an extension of another family' => [null, 'video/x-ms-asf', 'song.mp3', 'video/x-ms-asf'],
            'docx without declared type' => [null, 'application/zip', 'a.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            'zip named .zip' => [null, 'application/zip', 'a.zip', 'application/zip'],
            'detected type more precise than the extension' => [null, 'image/png', 'photo.jpg', 'image/png'],
            'unknown content without type, extension of a format libmagic does not know' => [null, 'application/octet-stream', 'a.indd', 'application/x-indesign'],
            'unknown content without type, image extension' => [null, 'application/octet-stream', 'photo.jpg', 'application/octet-stream'],
            'unknown content without type, document extension' => [null, 'application/octet-stream', 'a.pdf', 'application/octet-stream'],
            'unknown content without type, document extension with an obsolete type' => [null, 'application/octet-stream', 'a.pot', 'application/octet-stream'],
        ];
    }

    #[DataProvider('getFamilies')]
    public function testGetFamily(?string $type, string $expectedFamily): void
    {
        $this->assertSame($expectedFamily, ContentTypeDetector::getFamily($type));
    }

    public static function getFamilies(): array
    {
        return [
            ['image/svg+xml', ContentTypeDetector::FAMILY_IMAGE],
            ['image/gif', ContentTypeDetector::FAMILY_IMAGE],
            ['application/x-photoshop', ContentTypeDetector::FAMILY_IMAGE],
            ['video/mp4', ContentTypeDetector::FAMILY_AUDIO_VIDEO],
            ['audio/mpeg', ContentTypeDetector::FAMILY_AUDIO_VIDEO],
            ['application/ogg', ContentTypeDetector::FAMILY_AUDIO_VIDEO],
            ['application/pdf', ContentTypeDetector::FAMILY_DOCUMENT],
            ['text/plain; charset=utf-8', ContentTypeDetector::FAMILY_DOCUMENT],
            ['application/vnd.oasis.opendocument.text', ContentTypeDetector::FAMILY_DOCUMENT],
            ['application/vnd.ms-word.document.macroenabled.12', ContentTypeDetector::FAMILY_DOCUMENT],
            ['application/vnd.ms-excel.sheet.binary.macroenabled.12', ContentTypeDetector::FAMILY_DOCUMENT],
            ['application/vnd.ms-works', ContentTypeDetector::FAMILY_DOCUMENT],
            ['application/vnd.adobe.illustrator', ContentTypeDetector::FAMILY_IMAGE],
            ['application/x-mimearchive', ContentTypeDetector::FAMILY_OTHER],
            ['text/html', ContentTypeDetector::FAMILY_OTHER],
            ['application/zip', ContentTypeDetector::FAMILY_OTHER],
            [null, ContentTypeDetector::FAMILY_OTHER],
        ];
    }

    private function createTempFile(string $content): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ctd');
        file_put_contents($path, $content);

        return $path;
    }

    /**
     * @param array<string, string> $entries
     */
    private function createZip(array $entries): string
    {
        $path = tempnam(sys_get_temp_dir(), 'ctd');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::OVERWRITE);
        foreach ($entries as $name => $content) {
            $zip->addFromString($name, $content);
        }
        $zip->close();

        return $path;
    }
}
