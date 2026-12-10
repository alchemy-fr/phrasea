<?php

declare(strict_types=1);

namespace App\Tests\Unit\Rendition;

use Alchemy\RenditionFactory\Config\BuildConfigValidator;
use Alchemy\RenditionFactory\Config\ModuleOptionsResolver;
use Alchemy\RenditionFactory\Config\YamlLoader;
use Alchemy\RenditionFactory\FileFamilyGuesser;
use Alchemy\RenditionFactory\Transformer\Document\DocumentToPdfTransformerModule;
use Alchemy\RenditionFactory\Transformer\Document\Libreoffice\DocumentFormatDetector;
use Alchemy\RenditionFactory\Transformer\Document\Libreoffice\PdfConverter;
use Alchemy\RenditionFactory\Transformer\Document\PdfToImageTransformerModule;
use Alchemy\RenditionFactory\Transformer\DownloadTransformerModule;
use Alchemy\RenditionFactory\Transformer\ExtractEmbeddedPreviewTransformerModule;
use Alchemy\RenditionFactory\Transformer\Image\ContactSheet\ContactSheetGeneratorModule;
use Alchemy\RenditionFactory\Transformer\Image\Imagine\ImagineFilterFactory;
use Alchemy\RenditionFactory\Transformer\Image\Imagine\ImagineTransformerModule;
use Alchemy\RenditionFactory\Transformer\Image\SetDpiTransformerModule;
use Alchemy\RenditionFactory\Transformer\Video\AlbumArtworkTransformerModule;
use Alchemy\RenditionFactory\Transformer\Video\FFMpegTransformerModule;
use Alchemy\RenditionFactory\Transformer\Video\Format\AacFormat;
use Alchemy\RenditionFactory\Transformer\Video\Format\AnimatedGifFormat;
use Alchemy\RenditionFactory\Transformer\Video\Format\AnimatedPngFormat;
use Alchemy\RenditionFactory\Transformer\Video\Format\AnimatedWebpFormat;
use Alchemy\RenditionFactory\Transformer\Video\Format\GifFormat;
use Alchemy\RenditionFactory\Transformer\Video\Format\JpegFormat;
use Alchemy\RenditionFactory\Transformer\Video\Format\MkvFormat;
use Alchemy\RenditionFactory\Transformer\Video\Format\Mp3Format;
use Alchemy\RenditionFactory\Transformer\Video\Format\Mpeg4Format;
use Alchemy\RenditionFactory\Transformer\Video\Format\MpegFormat;
use Alchemy\RenditionFactory\Transformer\Video\Format\OgaFormat;
use Alchemy\RenditionFactory\Transformer\Video\Format\OgvFormat;
use Alchemy\RenditionFactory\Transformer\Video\Format\OutputFormatsDocumentation;
use Alchemy\RenditionFactory\Transformer\Video\Format\PngFormat;
use Alchemy\RenditionFactory\Transformer\Video\Format\QuicktimeFormat;
use Alchemy\RenditionFactory\Transformer\Video\Format\TiffFormat;
use Alchemy\RenditionFactory\Transformer\Video\Format\WavFormat;
use Alchemy\RenditionFactory\Transformer\Video\Format\WebmFormat;
use Alchemy\RenditionFactory\Transformer\Video\VideoSummaryTransformerModule;
use Alchemy\RenditionFactory\Transformer\Video\VideoToAnimationTransformerModule;
use Alchemy\RenditionFactory\Transformer\Video\VideoToFrameTransformerModule;
use Alchemy\RenditionFactory\Transformer\VoidTransformerModule;
use App\Service\Asset\Attribute\TemplateResolver;
use Imagine\Imagick\Imagine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ServiceLocator;

/**
 * The validator follows the family of the file along each chain of modules,
 * as long as it can be known before the build.
 */
class BuildConfigValidatorFamilyTest extends TestCase
{
    public function testTicketDefinitionIsRefused(): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage('Module "ffmpeg" (step 2 of "image") cannot take a file of family "image" as input; it accepts: video, audio');

        $this->validate(<<<'YAML'
image:
    transformations:
        - module: imagine
          options: {format: jpeg, filters: {thumbnail: {size: [800, 800], mode: inset}}}
        - module: ffmpeg
          description: degraded audio file on mp3
          options: {format: audio-mp3, audio_kilobitrate: 64}
YAML);
    }

    #[DataProvider('getRefusedDefinitions')]
    public function testIncompatibleChainIsRefused(string $yaml, string $message): void
    {
        $this->expectException(InvalidConfigurationException::class);
        $this->expectExceptionMessage($message);

        $this->validate($yaml);
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function getRefusedDefinitions(): iterable
    {
        yield 'ffmpeg on an image' => [<<<'YAML'
image:
    transformations:
        - module: ffmpeg
          options: {format: video-mpeg4}
YAML, 'Module "ffmpeg" (step 1 of "image") cannot take a file of family "image" as input; it accepts: video, audio'];

        yield 'ffmpeg on an unknown file' => [<<<'YAML'
unknown:
    transformations:
        - module: ffmpeg
          options: {format: audio-mp3}
YAML, 'Module "ffmpeg" (step 1 of "unknown") cannot take a file of family "unknown" as input'];

        yield 'ffmpeg on a video frame' => [<<<'YAML'
video:
    transformations:
        - module: video_to_frame
          options: {format: image-jpeg}
        - module: ffmpeg
          options: {format: video-mpeg4}
YAML, 'Module "ffmpeg" (step 2 of "video") cannot take a file of family "image" as input'];

        yield 'step counted in the definition, disabled modules included' => [<<<'YAML'
image:
    transformations:
        - module: imagine
          options: {format: jpeg}
        - module: download
          enabled: false
          options: {url: 'https://example.com/sound.mp3'}
        - module: ffmpeg
          options: {format: audio-mp3}
YAML, 'Module "ffmpeg" (step 3 of "image") cannot take a file of family "image" as input'];

        yield 'set_dpi on a video, after a void' => [<<<'YAML'
video:
    transformations:
        - module: void
        - module: set_dpi
          options: {dpi: 72}
YAML, 'Module "set_dpi" (step 2 of "video") cannot take a file of family "video" as input; it accepts: image'];

        yield 'pdf_to_image on an image' => [<<<'YAML'
image:
    transformations:
        - module: pdf_to_image
YAML, 'Module "pdf_to_image" (step 1 of "image") cannot take a file of family "image" as input; it accepts: document'];

        yield 'album_artwork on a video' => [<<<'YAML'
video:
    transformations:
        - module: album_artwork
          options: {format: image-jpeg}
YAML, 'Module "album_artwork" (step 1 of "video") cannot take a file of family "video" as input; it accepts: audio'];
    }

    #[DataProvider('getAcceptedDefinitions')]
    public function testCompatibleChainIsAccepted(string $yaml): void
    {
        $this->validate($yaml);
        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function getAcceptedDefinitions(): iterable
    {
        yield 'video to video' => [<<<'YAML'
video:
    transformations:
        - module: ffmpeg
          options: {format: video-mpeg4}
YAML];

        yield 'audio to audio' => [<<<'YAML'
audio:
    transformations:
        - module: ffmpeg
          options: {format: audio-mp3}
YAML];

        yield 'video to audio' => [<<<'YAML'
video:
    transformations:
        - module: ffmpeg
          options: {format: audio-mp3}
YAML];

        yield 'video frame to imagine' => [<<<'YAML'
video:
    transformations:
        - module: video_to_frame
          options: {format: image-jpeg}
        - module: imagine
          options: {format: webp}
YAML];

        yield 'album artwork to set_dpi' => [<<<'YAML'
audio:
    transformations:
        - module: album_artwork
          options: {format: image-jpeg}
        - module: set_dpi
          options: {dpi: 72}
YAML];

        yield 'templated format' => [<<<'YAML'
video:
    transformations:
        - module: ffmpeg
          options: {format: '{{ attr.format }}'}
        - module: set_dpi
          options: {dpi: 72}
YAML];

        yield 'disabled incompatible module' => [<<<'YAML'
image:
    transformations:
        - module: imagine
          options: {format: jpeg}
        - module: ffmpeg
          enabled: false
          options: {format: audio-mp3}
YAML];

        yield 'download then ffmpeg' => [<<<'YAML'
image:
    transformations:
        - module: download
          options: {url: 'https://example.com/sound.mp3'}
        - module: ffmpeg
          options: {format: audio-mp3}
YAML];

        yield 'document to pdf to image' => [<<<'YAML'
document:
    transformations:
        - module: document_to_pdf
        - module: pdf_to_image
        - module: set_dpi
          options: {dpi: 72}
YAML];

        yield 'presentation to pdf to image' => [<<<'YAML'
unknown:
    transformations:
        - module: document_to_pdf
        - module: pdf_to_image
YAML];

        yield 'embedded preview of a video' => [<<<'YAML'
video:
    transformations:
        - module: extract_embedded_preview
        - module: ffmpeg
          options: {format: video-mpeg4}
YAML];
    }

    #[DataProvider('getShippedDefinitions')]
    public function testShippedDefinitionIsAccepted(string $file): void
    {
        $this->createValidator()->validate(new YamlLoader()->load($file));
        $this->addToAssertionCount(1);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function getShippedDefinitions(): iterable
    {
        $files = glob(__DIR__.'/../../../src/Service/Workspace/renditions/*.yaml');
        self::assertNotEmpty($files);
        foreach ($files as $file) {
            yield basename($file) => [$file];
        }
    }

    private function validate(string $yaml): void
    {
        $this->createValidator()->validate(new YamlLoader()->parse($yaml));
    }

    private function createValidator(): BuildConfigValidator
    {
        $formatClasses = [
            AacFormat::class, AnimatedGifFormat::class, AnimatedPngFormat::class, AnimatedWebpFormat::class,
            GifFormat::class, JpegFormat::class, MkvFormat::class, Mp3Format::class, Mpeg4Format::class,
            MpegFormat::class, OgaFormat::class, OgvFormat::class, PngFormat::class, QuicktimeFormat::class,
            TiffFormat::class, WavFormat::class, WebmFormat::class,
        ];
        $factories = [];
        foreach ($formatClasses as $class) {
            $factories[$class::getFormat()] = static fn () => new $class();
        }
        $formats = new ServiceLocator($factories);

        $templateResolver = new TemplateResolver();
        $optionsResolver = new ModuleOptionsResolver($templateResolver);
        $imagine = new Imagine();
        $formatsDocumentation = new OutputFormatsDocumentation($formats);
        $logger = new NullLogger();

        return new BuildConfigValidator(
            new ServiceLocator([
                FFMpegTransformerModule::NAME => fn () => new FFMpegTransformerModule($formats, $optionsResolver, $imagine, $formatsDocumentation),
                VideoToFrameTransformerModule::NAME => fn () => new VideoToFrameTransformerModule($formats, $optionsResolver, $formatsDocumentation),
                VideoToAnimationTransformerModule::NAME => fn () => new VideoToAnimationTransformerModule($formats, $optionsResolver, $formatsDocumentation),
                VideoSummaryTransformerModule::NAME => fn () => new VideoSummaryTransformerModule($formats, $optionsResolver, $imagine, $formatsDocumentation),
                AlbumArtworkTransformerModule::NAME => fn () => new AlbumArtworkTransformerModule($formats, $optionsResolver, $formatsDocumentation),
                SetDpiTransformerModule::NAME => fn () => new SetDpiTransformerModule($logger),
                PdfToImageTransformerModule::NAME => fn () => new PdfToImageTransformerModule(),
                ImagineTransformerModule::NAME => fn () => new ImagineTransformerModule(new ImagineFilterFactory($imagine, $templateResolver)),
                ExtractEmbeddedPreviewTransformerModule::NAME => fn () => new ExtractEmbeddedPreviewTransformerModule($logger),
                DocumentToPdfTransformerModule::NAME => fn () => new DocumentToPdfTransformerModule(new PdfConverter(), new DocumentFormatDetector()),
                VoidTransformerModule::NAME => fn () => new VoidTransformerModule(),
                DownloadTransformerModule::NAME => fn () => new DownloadTransformerModule(new FileFamilyGuesser()),
            ]),
            new ServiceLocator([ContactSheetGeneratorModule::NAME => fn () => new ContactSheetGeneratorModule($imagine)]),
        );
    }
}
