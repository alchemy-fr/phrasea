<?php

namespace Alchemy\RenditionFactory\Transformer\Video;

use Alchemy\RenditionFactory\Config\ModuleOptionsResolver;
use Alchemy\RenditionFactory\Context\TransformationContextInterface;
use Alchemy\RenditionFactory\DTO\FamilyEnum;
use Alchemy\RenditionFactory\DTO\InputFileInterface;
use Alchemy\RenditionFactory\DTO\OutputFile;
use Alchemy\RenditionFactory\DTO\OutputFileInterface;
use Alchemy\RenditionFactory\Transformer\Documentation;
use Alchemy\RenditionFactory\Transformer\FamilyAwareModuleInterface;
use Alchemy\RenditionFactory\Transformer\TransformerConfigHelper;
use Alchemy\RenditionFactory\Transformer\TransformerModuleInterface;
use Alchemy\RenditionFactory\Transformer\Video\FFMpeg\Format\Artwork;
use Alchemy\RenditionFactory\Transformer\Video\Format\FormatInterface;
use Alchemy\RenditionFactory\Transformer\Video\Format\GifFormat;
use Alchemy\RenditionFactory\Transformer\Video\Format\JpegFormat;
use Alchemy\RenditionFactory\Transformer\Video\Format\OutputFormatsDocumentation;
use Alchemy\RenditionFactory\Transformer\Video\Format\PngFormat;
use Alchemy\RenditionFactory\Transformer\Video\Format\TiffFormat;
use FFMpeg\Media\Audio;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\DependencyInjection\Attribute\AutowireLocator;
use Symfony\Component\DependencyInjection\ServiceLocator;

#[AsTaggedItem(index: self::NAME)]
final readonly class AlbumArtworkTransformerModule implements TransformerModuleInterface, FamilyAwareModuleInterface
{
    public const string NAME = 'album_artwork';

    public function __construct(
        #[AutowireLocator(FormatInterface::TAG)] private ServiceLocator $formats,
        private ModuleOptionsResolver $optionsResolver,
        private OutputFormatsDocumentation $outputFormatsDocumentation,
        private int $maxTimeout = FFMpegHelper::DEFAULT_MAX_TIMEOUT,
    ) {
    }

    public static function getName(): string
    {
        return self::NAME;
    }

    public static function getSupportedInputFamilies(): ?array
    {
        return [FamilyEnum::Audio];
    }

    public function getOutputFamily(array $options, FamilyEnum $inputFamily): ?FamilyEnum
    {
        return ModuleCommonArgs::getOutputFamily($this->formats, self::getSupportedOutputFormats(), $options);
    }

    private static function getSupportedOutputFormats(): array
    {
        return [
            GifFormat::getFormat(),
            JpegFormat::getFormat(),
            PngFormat::getFormat(),
            TiffFormat::getFormat(),
        ];
    }

    public function getDocumentation(): Documentation
    {
        $treeBuilder = TransformerConfigHelper::createBaseTree(self::getName());
        $this->buildConfiguration($treeBuilder->getRootNode()->children());

        return new Documentation(
            $treeBuilder,
            <<<HEADER
            Extract the artwork (cover) of an audio file.
            HEADER,
            $this->outputFormatsDocumentation->listFormats(self::getSupportedOutputFormats()),
        );
    }

    public function buildConfiguration(NodeBuilder $builder): void
    {
        // @formatter:off
        $builder
            ->arrayNode('options')
            ->children()
                ->scalarNode('format')
                    ->isRequired()
                    ->info('output format')
                    ->example('image-jpeg')
                ->end()
                ->scalarNode('extension')
                    ->defaultValue('default extension from format')
                    ->info('extension of the output file')
                    ->example('jpg')
                ->end()
            ->end()
        ;
        // @formatter:on
    }

    public function transform(InputFileInterface $inputFile, array $options, TransformationContextInterface $context): OutputFileInterface
    {
        $context->log("Applying '".self::getName()."' module");

        if (FamilyEnum::Audio !== $inputFile->getFamily()) {
            throw new \InvalidArgumentException(sprintf('Module "%s" cannot take a file of family "%s" as input, only audio', self::getName(), $inputFile->getFamily()->value));
        }

        $commonArgs = new ModuleCommonArgs($this->formats, self::getSupportedOutputFormats(), $options, $context, $this->optionsResolver, $this->maxTimeout);
        $outputFormat = $commonArgs->getOutputFormat();

        /** @var Audio $audio */
        $audio = $commonArgs->getFFMpeg()->open($inputFile->getPath());

        $outputPath = $context->createTmpFilePath($commonArgs->getExtension());

        // php-ffmpeg requires a "AudioInterface" output format; Artwork is a subclass of DefaultAudio
        try {
            $audio->save(new Artwork(), $outputPath);
        } catch (\FFMpeg\Exception\RuntimeException $e) {
            $context->log('Failed to extract album artwork: '.$e->getMessage());

            unset($audio);
            gc_collect_cycles();

            return $inputFile->createOutputFile();
        }

        unset($audio);
        gc_collect_cycles();

        return new OutputFile(
            $outputPath,
            $outputFormat->getMimeType(),
            $outputFormat->getFamily(),
            false,
        );
    }
}
