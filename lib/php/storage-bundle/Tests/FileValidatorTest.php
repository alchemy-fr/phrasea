<?php

declare(strict_types=1);

namespace Alchemy\StorageBundle\Tests;

use Alchemy\StorageBundle\Upload\ContentTypeMismatchException;
use Alchemy\StorageBundle\Upload\FileValidator;
use Alchemy\StorageBundle\Upload\ForbiddenContentException;
use Alchemy\StorageBundle\Upload\ValidatedContentType;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

class FileValidatorTest extends TestCase
{
    private const string PNG = "\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\xdac\xf8\xcf\xc0\xf0\x1f\x00\x05\x00\x01\xff\x89\x99=\x1d\x00\x00\x00\x00IEND\xaeB`\x82";
    /**
     * The ASF Header Object GUID, all libmagic needs to name the container.
     */
    private const string ASF = "\x30\x26\xB2\x75\x8E\x66\xCF\x11\xA6\xD9\x00\xAA\x00\x62\xCE\x6C\xEE\x01\x00\x00\x00\x00\x00\x00\x05\x00\x00\x00\x01\x02";
    /**
     * ALLOWED_FILE_TYPES of the .env file at the root of the repository.
     */
    private const string DEFAULT_ALLOWED_TYPES = 'image/*(.jpg,.jpeg,.jpe,.jfif,.bmp,.tif,.tiff,.gif,.png,.apng,.heic,.webp,.svg,.svgz,.psd,.psb,.psdt,.dng,.emf,.wmf,.eps,.epsf,.epsi),application/*(.pdf,.doc,.docx,.docm,.dot,.dotx,.dotm,.xls,.xlsx,.xlsm,.xlsb,.xlt,.xltx,.xltm,.xlam,.xlw,.ppt,.pptx,.pptm,.pot,.potx,.potm,.pps,.ppsx,.ppsm,.ppa,.ppam,.odt,.ods,.rtf,.wps,.csv,.xml,.psd,.psb,.psdt,.ai,.ait,.eps,.epsf,.epsi,.ps,.emf,.wmf,.mht,.mhtml,.idml,.idms,.icml,.aep,.prproj,.ogg),text/*(.txt,.csv,.htm,.html,.xml,.rtf),video/*(.mpg,.mpeg,.mov,.avi,.mp2,.mp4,.m4v,.mkv,.hevc,.wmv,.webm,.ogv,.ogg),audio/*(.aac,.aiff,.wav,.mp3,.mp2,.m4a,.wma,.ogg,.oga),application/x-indesign(.indd,.indt)';
    private const string ALLOWED_TYPES = 'image/*(.jpg,.jpeg,.png,.svg),application/*(.pdf,.doc),video/*(.mp4,.mov),audio/*(.mp3,.wav),application/x-indesign(.indd),text/csv';

    #[DataProvider('getAcceptedFiles')]
    public function testAcceptedCouple(string $path, ?string $type): void
    {
        $this->expectNotToPerformAssertions();

        (new FileValidator(self::ALLOWED_TYPES))->validateFile($path, $type);
    }

    public static function getAcceptedFiles(): array
    {
        return [
            ['a/b/foo.jpg', 'image/jpeg'],
            ['foo.JPG', 'IMAGE/JPEG'],
            ['foo.png', 'image/png; charset=binary'],
            ['foo.svg', 'image/svg+xml'],
            ['foo.pdf', 'application/pdf'],
            ['foo.mp4', 'video/mp4'],
            ['foo.mp3', 'audio/mpeg'],
            ['foo.indd', 'application/x-indesign'],
            'type guessed from the extension' => ['foo.jpg', null],
            'type without extensions, own extension' => ['foo.csv', 'text/csv'],
        ];
    }

    #[DataProvider('getRefusedFiles')]
    public function testRefusedCouple(string $path, ?string $type): void
    {
        $this->expectException(BadRequestHttpException::class);

        (new FileValidator(self::ALLOWED_TYPES))->validateFile($path, $type);
    }

    public static function getRefusedFiles(): array
    {
        return [
            'html declared with an image extension' => ['foo.jpg', 'text/html'],
            'image with an extension of another type' => ['foo.pdf', 'image/jpeg'],
            'video extension declared as audio' => ['foo.mp4', 'audio/mpeg'],
            'html extension' => ['foo.html', 'image/jpeg'],
            'unlisted type' => ['foo.zip', 'application/zip'],
            'no extension' => ['foo', 'image/jpeg'],
            'invalid type' => ['foo.jpg', 'jpeg'],
            'type without extensions, foreign extension' => ['foo.jpg', 'text/csv'],
            'indd with another type' => ['foo.indd', 'text/html'],
            'unknown extension without type' => ['foo.xyz', null],
        ];
    }

    #[DataProvider('getWildcardTypes')]
    public function testWildcardTypeIsRefused(string $allowedTypes): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new FileValidator($allowedTypes))->validateFile('foo.indd', 'application/x-indesign');
    }

    public static function getWildcardTypes(): array
    {
        return [
            ['*/*(.indd)'],
            ['image/*(.jpg),*/*'],
            ['*/jpeg(.jpg)'],
        ];
    }

    public function testEmptyConfigurationAcceptsEverything(): void
    {
        $this->expectNotToPerformAssertions();

        (new FileValidator(''))->validateFile('foo.html', 'text/html');
    }

    public function testMissingSeparatorBetweenTypes(): void
    {
        $validator = new FileValidator('video/*(.mp4)audio/*(.wav)');
        $validator->validateFile('foo.wav', 'audio/wav');

        $this->expectException(BadRequestHttpException::class);
        $validator->validateFile('foo.wav', 'video/mp4');
    }

    public function testValidContent(): void
    {
        $this->assertEquals(new ValidatedContentType('image/png', 'image/png'), (new FileValidator(self::ALLOWED_TYPES))->validateHead(self::PNG, 'foo.png', 'image/png'));
        // The type of the content is checked, with the file name
        $this->assertEquals(new ValidatedContentType('image/png', 'image/png'), (new FileValidator('image/png(.jpg)'))->validateHead(self::PNG, 'foo.jpg', 'image/jpeg'));
    }

    public function testWmaContentInItsAsfContainerIsAccepted(): void
    {
        $validator = new FileValidator('audio/*(.mp3,.wma),video/*(.mp4)');
        // The detected type is the container, the type to store is the audio format of the extension
        $this->assertEquals(new ValidatedContentType('video/x-ms-asf', 'audio/x-ms-wma'), $validator->validateHead(self::ASF, 'song.wma', 'video/x-ms-asf'));
        $this->assertEquals(new ValidatedContentType('video/x-ms-asf', 'audio/x-ms-wma'), $validator->validateHead(self::ASF, 'song.wma', null));
        $this->assertEquals(new ValidatedContentType('video/x-ms-asf', 'audio/x-ms-wma'), $validator->validateHead(self::ASF, 'song.wma', 'audio/x-ms-wma'));
    }

    public function testWmvWithoutTypeIsAVideo(): void
    {
        $this->expectNotToPerformAssertions();

        (new FileValidator('audio/*(.mp3,.wma),video/*(.mp4,.wmv)'))->validateFile('clip.wmv', null);
    }

    public function testContentOfAnotherFamilyIsRefused(): void
    {
        $this->expectException(ContentTypeMismatchException::class);
        $this->expectExceptionMessage('Declared type "image/jpeg", content is "text/html"');

        // Whatever the allowed types
        (new FileValidator(''))->validateHead('<!DOCTYPE html><html><body><script>alert(1)</script></body></html>', 'foo.jpg', 'image/jpeg');
    }

    public function testContentOfANotAllowedTypeIsRefused(): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('File type "image/svg+xml" with extension "jpg" is not allowed');

        (new FileValidator('image/jpeg(.jpg),image/png(.png)'))->validateHead('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>', 'foo.jpg', 'image/jpeg');
    }

    public function testForbiddenContentIsRefused(): void
    {
        $this->expectException(ForbiddenContentException::class);

        (new FileValidator(''))->validateHead("#EXTM3U\n#EXTINF:10,\nfile:///etc/passwd\n", 'foo.mp4', 'video/mp4');
    }

    public function testValidFileContent(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'fvt');
        file_put_contents($path, self::PNG);
        try {
            $this->assertEquals(new ValidatedContentType('image/png', 'image/png'), (new FileValidator(self::ALLOWED_TYPES))->validateFileContent($path, 'foo.png', null));
        } finally {
            unlink($path);
        }
    }

    public function testArrayConfiguration(): void
    {
        $validator = new FileValidator(['image/*' => ['.JPG', 'png']]);
        $validator->validateFile('foo.jpg', 'image/jpeg');
        $validator->validateFile('foo.png', 'image/png');

        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('File type "text/html" with extension "jpg" is not allowed. Allowed types are image/* (.jpg, .png)');
        $validator->validateFile('foo.jpg', 'text/html');
    }

    public function testMisplacedExtensionIsNamedInTheRefusal(): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('File type "application/postscript" with extension "ai" is not allowed. The configuration lists ".ai" under image/* only, which none of its types (application/illustrator, application/postscript, application/vnd.adobe.illustrator) matches: list it under application/illustrator or application/*. Allowed types are image/* (.jpg, .ai)');

        (new FileValidator('image/*(.jpg,.ai)'))->validateFile('logo.ai', 'application/postscript');
    }

    public function testExtensionWithAPreferredTypeIsNamedInTheRefusal(): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('File type "application/x-indesign" with extension "indd" is not allowed. The configuration lists ".indd" under image/* only, which none of its types (application/x-indesign) matches: list it under application/x-indesign or application/*. Allowed types are image/* (.jpg, .indd)');

        (new FileValidator('image/*(.jpg,.indd)'))->validateFile('file1.indd', 'application/x-indesign');
    }

    public function testExtensionUnknownToTheMimeDatabaseIsNamedInTheRefusal(): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('File type "application/x-indesign" with extension "indb" is not allowed. The configuration lists ".indb" under image/* only, which does not match the type of this file (application/x-indesign). Allowed types are image/* (.jpg, .indb)');

        (new FileValidator('image/*(.jpg,.indb)'))->validateFile('book.indb', 'application/x-indesign');
    }

    public function testRefusalOfAWellPlacedExtensionHasNoDiagnostic(): void
    {
        $this->expectException(BadRequestHttpException::class);
        $this->expectExceptionMessage('File type "text/html" with extension "jpg" is not allowed. Allowed types are image/* (.jpg)');

        (new FileValidator('image/*(.jpg)'))->validateFile('foo.jpg', 'text/html');
    }

    public function testExtensionAlsoListedUnderItsOwnTypeHasNoDiagnostic(): void
    {
        try {
            (new FileValidator('image/*(.jpg,.ai),application/*(.ai)'))->validateFile('foo.ai', 'text/html');
            $this->fail('The file should be refused');
        } catch (BadRequestHttpException $e) {
            $this->assertStringNotContainsString('The configuration lists', $e->getMessage());
        }
    }

    public function testMisplacedExtensionIsLoggedOnce(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                $this->stringContains('".ai" is listed under image/*, which matches none of its types (application/illustrator, application/postscript, application/vnd.adobe.illustrator)'),
                $this->callback(static fn (array $context): bool => ['image/*'] === ($context['misplaced']['ai']['masks'] ?? null)),
            );

        $validator = new FileValidator('image/*(.jpg,.ai)', $logger);
        $validator->validateFile('foo.jpg', 'image/jpeg');
        $validator->validateFile('bar.jpg', 'image/jpeg');
    }

    public function testExtensionWithAPreferredTypeIsLogged(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())
            ->method('warning')
            ->with(
                $this->stringContains('".indd" is listed under image/*, which matches none of its types (application/x-indesign)'),
                $this->callback(static fn (array $context): bool => ['image/*'] === ($context['misplaced']['indd']['masks'] ?? null)),
            );

        (new FileValidator('image/*(.jpg,.indd)', $logger))->validateFile('foo.jpg', 'image/jpeg');
    }

    #[DataProvider('getConfigurationsWithoutMisplacedExtension')]
    public function testNoWarningWithoutMisplacedExtension(string $allowedTypes): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('warning');

        try {
            (new FileValidator($allowedTypes, $logger))->validateFile('foo.jpg', 'image/jpeg');
        } catch (BadRequestHttpException) {
        }
    }

    /**
     * @return array<string, array{string}>
     */
    public static function getConfigurationsWithoutMisplacedExtension(): array
    {
        return [
            'default test configuration' => [self::ALLOWED_TYPES],
            'octet-stream lists any extension' => ['application/octet-stream(.ai)'],
            'extension unknown to the MIME database' => ['image/*(.jpg,.indb,.inx)'],
            'type libmagic gives to some files of the family' => ['application/*(.epsf,.ogg)'],
            'default configuration' => [self::DEFAULT_ALLOWED_TYPES],
        ];
    }

    /**
     * The extensions of the default configuration, with the type browsers give
     * them, or the one the clients give when the browser gives none.
     */
    #[DataProvider('getDefaultExtensions')]
    public function testDefaultConfigurationAcceptsItsExtensions(string $extension, ?string $type): void
    {
        $this->expectNotToPerformAssertions();

        (new FileValidator(self::DEFAULT_ALLOWED_TYPES))->validateFile('file.'.$extension, $type);
    }

    public static function getDefaultExtensions(): iterable
    {
        $types = [
            'aac' => 'audio/aac', 'aep' => 'application/vnd.adobe.aftereffects.project', 'ai' => 'application/illustrator',
            'ait' => 'application/illustrator', 'bmp' => 'image/bmp', 'csv' => 'text/csv', 'dng' => 'image/x-adobe-dng',
            'doc' => 'application/msword', 'docm' => 'application/vnd.ms-word.document.macroEnabled.12',
            'docx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'dot' => 'application/msword',
            'dotm' => 'application/vnd.ms-word.template.macroEnabled.12',
            'dotx' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.template', 'emf' => 'image/emf',
            'eps' => 'application/postscript', 'epsf' => 'image/x-eps', 'epsi' => 'image/x-eps', 'gif' => 'image/gif',
            'heic' => 'image/heic', 'htm' => 'text/html', 'html' => 'text/html', 'icml' => 'application/vnd.adobe.incopy-icml',
            'idml' => 'application/vnd.adobe.indesign-idml-package', 'idms' => 'application/vnd.adobe.indesign-idms',
            'indd' => 'application/x-indesign', 'indt' => 'application/x-indesign', 'jfif' => 'image/jpeg', 'jpe' => 'image/jpeg',
            'jpeg' => 'image/jpeg', 'jpg' => 'image/jpeg', 'm4a' => 'audio/x-m4a', 'mht' => 'application/x-mimearchive',
            'mhtml' => 'application/x-mimearchive', 'mov' => 'video/quicktime', 'mp3' => 'audio/mpeg', 'mp4' => 'video/mp4',
            'ods' => 'application/vnd.oasis.opendocument.spreadsheet', 'odt' => 'application/vnd.oasis.opendocument.text',
            'pdf' => 'application/pdf', 'png' => 'image/png', 'pot' => 'application/vnd.ms-powerpoint',
            'potm' => 'application/vnd.ms-powerpoint.template.macroEnabled.12',
            'potx' => 'application/vnd.openxmlformats-officedocument.presentationml.template', 'ppa' => 'application/vnd.ms-powerpoint',
            'ppam' => 'application/vnd.ms-powerpoint.addin.macroEnabled.12', 'pps' => 'application/vnd.ms-powerpoint',
            'ppsm' => 'application/vnd.ms-powerpoint.slideshow.macroEnabled.12',
            'ppsx' => 'application/vnd.openxmlformats-officedocument.presentationml.slideshow', 'ppt' => 'application/vnd.ms-powerpoint',
            'pptm' => 'application/vnd.ms-powerpoint.presentation.macroEnabled.12',
            'pptx' => 'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'prproj' => 'application/vnd.adobe.premiere-project', 'ps' => 'application/postscript',
            'psb' => 'image/vnd.adobe.photoshop', 'psd' => 'image/vnd.adobe.photoshop', 'psdt' => 'image/vnd.adobe.photoshop',
            'rtf' => 'application/rtf', 'svg' => 'image/svg+xml', 'svgz' => 'image/svg+xml', 'tif' => 'image/tiff',
            'tiff' => 'image/tiff', 'txt' => 'text/plain', 'wav' => 'audio/wav', 'webp' => 'image/webp', 'wmf' => 'image/wmf',
            'wmv' => 'video/x-ms-wmv', 'wps' => 'application/vnd.ms-works', 'xlam' => 'application/vnd.ms-excel.addin.macroEnabled.12',
            'xls' => 'application/vnd.ms-excel', 'xlsb' => 'application/vnd.ms-excel.sheet.binary.macroEnabled.12',
            'xlsm' => 'application/vnd.ms-excel.sheet.macroEnabled.12',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet', 'xlt' => 'application/vnd.ms-excel',
            'xltm' => 'application/vnd.ms-excel.template.macroEnabled.12',
            'xltx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.template', 'xlw' => 'application/vnd.ms-excel',
            'xml' => 'application/xml',
        ];

        foreach ($types as $extension => $type) {
            yield $extension.' as '.$type => [$extension, $type];
            yield $extension.' without type' => [$extension, null];
        }
    }

    /**
     * The type of the content of the files of the default configuration, when it
     * is not the type they are sent with.
     */
    #[DataProvider('getDefaultContents')]
    public function testDefaultConfigurationAcceptsTheContentOfItsFormats(string $head, string $filename, ?string $declaredType, string $expectedType): void
    {
        $this->assertSame($expectedType, (new FileValidator(self::DEFAULT_ALLOWED_TYPES))->validateHead($head, $filename, $declaredType)->type);
    }

    public static function getDefaultContents(): array
    {
        return [
            'docm' => [FormatSamples::ooxml('word'), 'a.docm', 'application/vnd.ms-word.document.macroEnabled.12', 'application/vnd.ms-word.document.macroenabled.12'],
            'xlsb without type' => [FormatSamples::ooxml('xl'), 'a.xlsb', null, 'application/vnd.ms-excel.sheet.binary.macroenabled.12'],
            'ppsx' => [FormatSamples::ooxml('ppt'), 'a.ppsx', 'application/vnd.openxmlformats-officedocument.presentationml.slideshow', 'application/vnd.openxmlformats-officedocument.presentationml.slideshow'],
            'idml' => [FormatSamples::mimetypePackage('application/vnd.adobe.indesign-idml-package'), 'a.idml', 'application/vnd.adobe.indesign-idml-package', 'application/vnd.adobe.indesign-idml-package'],
            'icml' => [FormatSamples::INCOPY, 'a.icml', 'application/vnd.adobe.incopy-icml', 'application/vnd.adobe.incopy-icml'],
            'idms without type' => [FormatSamples::INDESIGN_SNIPPET, 'a.idms', null, 'application/vnd.adobe.indesign-idms'],
            'indd without type' => [FormatSamples::INDESIGN, 'a.indd', null, 'application/x-indesign'],
            'prproj' => [FormatSamples::premiereProject(), 'a.prproj', 'application/vnd.adobe.premiere-project', 'application/vnd.adobe.premiere-project'],
            'aep' => [FormatSamples::AFTER_EFFECTS, 'a.aep', 'application/vnd.adobe.aftereffects.project', 'application/vnd.adobe.aftereffects.project'],
            'svgz' => [FormatSamples::svgz(), 'a.svgz', 'image/svg+xml', 'image/svg+xml'],
            'mht as a message' => [FormatSamples::MHT, 'a.mht', 'message/rfc822', 'application/x-mimearchive'],
            'emf' => [FormatSamples::EMF, 'a.emf', 'image/x-emf', 'image/x-emf'],
            'wmf without type' => [FormatSamples::WMF, 'a.wmf', null, 'application/wmf'],
            'eps' => [FormatSamples::EPS, 'a.eps', 'application/postscript', 'application/postscript'],
            'eps with a preview' => [FormatSamples::EPS_DOS, 'a.eps', 'application/postscript', 'image/x-eps'],
            'epsf' => [FormatSamples::EPS, 'a.epsf', 'image/x-eps', 'application/postscript'],
            'ai' => [FormatSamples::PDF, 'a.ai', 'application/illustrator', 'application/illustrator'],
            'ai older than CS' => [FormatSamples::ILLUSTRATOR_PS, 'a.ai', 'application/postscript', 'application/postscript'],
            'jfif' => [FormatSamples::JPEG, 'a.jfif', 'image/jpeg', 'image/jpeg'],
            'tiff' => [FormatSamples::TIFF, 'a.tiff', 'image/tiff', 'image/tiff'],
            'psdt' => [FormatSamples::PSD, 'a.psdt', null, 'image/vnd.adobe.photoshop'],
            'html' => [FormatSamples::HTML, 'a.html', 'text/html', 'text/html'],
            'xml' => [FormatSamples::XML, 'a.xml', 'application/xml', 'text/xml'],
            'rtf' => [FormatSamples::RTF, 'a.rtf', 'application/rtf', 'text/rtf'],
            'csv opened by Excel' => [FormatSamples::CSV, 'a.csv', 'application/vnd.ms-excel', 'text/csv'],
            'txt' => [FormatSamples::TEXT, 'a.txt', 'text/plain', 'text/plain'],
        ];
    }
}
