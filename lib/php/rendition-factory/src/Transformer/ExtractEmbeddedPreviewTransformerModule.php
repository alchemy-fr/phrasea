<?php

namespace Alchemy\RenditionFactory\Transformer;

use Alchemy\RenditionFactory\Context\TransformationContextInterface;
use Alchemy\RenditionFactory\DTO\FamilyEnum;
use Alchemy\RenditionFactory\DTO\InputFileInterface;
use Alchemy\RenditionFactory\DTO\OutputFile;
use Alchemy\RenditionFactory\DTO\OutputFileInterface;
use PHPExiftool\Exiftool;
use Psr\Log\LoggerInterface;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: self::NAME)]
final readonly class ExtractEmbeddedPreviewTransformerModule implements TransformerModuleInterface, FamilyAwareModuleInterface
{
    public const string NAME = 'extract_embedded_preview';

    public function __construct(
        private readonly LoggerInterface $logger,
    ) {
    }

    public static function getName(): string
    {
        return self::NAME;
    }

    public static function getSupportedInputFamilies(): ?array
    {
        return null;
    }

    public function getOutputFamily(array $options, FamilyEnum $inputFamily): ?FamilyEnum
    {
        // Without an embedded preview, the input file goes through unchanged
        return FamilyEnum::Image === $inputFamily ? FamilyEnum::Image : null;
    }

    public function getDocumentation(): Documentation
    {
        $treeBuilder = TransformerConfigHelper::createBaseTree(self::getName());
        $this->buildConfiguration($treeBuilder->getRootNode()->children());

        return new Documentation(
            $treeBuilder,
            <<<HEADER
            Extract the embedded preview from a document, if it exists. If the document does not contain an embedded preview, the original document will be returned.
            HEADER
        );
    }

    public function buildConfiguration(NodeBuilder $builder): void
    {
        // @formatter:off
        $builder
            ->arrayNode('options')
                ->children()
                    ->arrayNode('eligible_types')
                        ->scalarPrototype()->end()
                    ->end()
                ->end()
                ->ignoreExtraKeys(false)
            ->end()
        ;
        // @formatter:on
    }

    public function transform(InputFileInterface $inputFile, array $options, TransformationContextInterface $context): OutputFileInterface
    {
        $defaultEligibleTypes = [
            'application/illustrator',
            'application/x-indesign',
        ];

        $eligibleTypes = $options['eligible_types'] ?? $defaultEligibleTypes;

        if (!in_array($inputFile->getType(), $eligibleTypes)) {
            return $inputFile->createOutputFile();
        }

        $exiftool = new Exiftool($this->logger);
        $pathFile = $inputFile->getPath();
        $outputDir = $context->getWorkingDirectory().'/'.uniqid('extracted-preview');

        if (!is_dir($outputDir) && !mkdir($outputDir, 0755, true) && !is_dir($outputDir)) {
            throw new \RuntimeException(sprintf('Directory "%s" was not created', $outputDir));
        }

        $realOutputDir = realpath($outputDir);
        if (false === $realOutputDir) {
            throw new \RuntimeException(sprintf('Directory "%s" does not exist', $outputDir));
        }

        $command = [
            '-if',
            '$picture',
            '-b',
            '-Picture',
            '-w',
            $realOutputDir.'/Picture%c.jpg',
            '-execute',
            '-if',
            '$photoshopthumbnail',
            '-b',
            '-PhotoshopThumbnail',
            '-w',
            $realOutputDir.'/PhotoshopThumbnail%c.jpg',
            '-execute',
            '-if',
            '$jpgfromraw',
            '-b',
            '-jpgfromraw',
            '-w',
            $realOutputDir.'/JpgFromRaw%c.jpg',
            '-execute',
            '-if',
            '$previewimage',
            '-b',
            '-previewimage',
            '-w',
            $realOutputDir.'/PreviewImage%c.jpg',
            '-execute',
            '-if',
            '$xmp:pageimage',
            '-b',
            '-xmp:pageimage',
            '-w',
            $realOutputDir.'/XmpPageimage%c.jpg',
            '-execute',
            '-if',
            '$xmp:thumbnailimage',
            '-b',
            '-xmp:thumbnailimage',
            '-w',
            $realOutputDir.'/XmpThumbnailImage%c.jpg',
            '-common_args',
            '-q',
            '-m',
            $pathFile,
        ];

        try {
            $exiftool->executeCommand($command);
        } catch (\Exception $e) {
            $this->logger->warning(sprintf('Extracting embedded preview for file %s: %s', $inputFile->getPath(), $e->getMessage()));
        }

        $files = new \DirectoryIterator($realOutputDir);

        $selected = null;
        $size = null;

        foreach ($files as $file) {
            if ($file->isDir() || $file->isDot()) {
                continue;
            }

            if (is_null($selected) || $file->getSize() > $size) {
                $selected = $file->getPathname();
                $size = $file->getSize();
            }
        }

        if ($selected) {
            $this->logger->info(sprintf('Embedded preview found for file %s, returning extracted preview size=%s', $inputFile->getPath(), $size));

            $copyOrientationCmd = [
                '-TagsFromFile',
                $pathFile,
                '-Orientation',
                $selected,
            ];

            try {
                $exiftool->executeCommand($copyOrientationCmd);
            } catch (\Exception $e) {
                $this->logger->warning(sprintf('Failed copying orientation for file %s: %s', $inputFile->getPath(), $e->getMessage()));
            }

            return new OutputFile(
                $selected,
                'image/jpeg',
                FamilyEnum::Image,
                false
            );
        }
        $this->logger->info(sprintf('No embedded preview found for file %s, returning original file', $inputFile->getPath()));

        return $inputFile->createOutputFile();
    }
}
