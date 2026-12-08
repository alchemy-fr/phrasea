<?php

namespace Alchemy\RenditionFactory\Transformer\Image;

use Alchemy\RenditionFactory\Context\TransformationContextInterface;
use Alchemy\RenditionFactory\DTO\FamilyEnum;
use Alchemy\RenditionFactory\DTO\InputFileInterface;
use Alchemy\RenditionFactory\DTO\OutputFile;
use Alchemy\RenditionFactory\DTO\OutputFileInterface;
use Alchemy\RenditionFactory\Transformer\Documentation;
use Alchemy\RenditionFactory\Transformer\FamilyAwareModuleInterface;
use Alchemy\RenditionFactory\Transformer\TransformerConfigHelper;
use Alchemy\RenditionFactory\Transformer\TransformerModuleInterface;
use PHPExiftool\Driver\Metadata\MetadataBag;
use PHPExiftool\Exiftool;
use PHPExiftool\Writer;
use Psr\Log\LoggerInterface;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: self::NAME)]
final readonly class SetDpiTransformerModule implements TransformerModuleInterface, FamilyAwareModuleInterface
{
    public const string NAME = 'set_dpi';

    public function __construct(private LoggerInterface $logger)
    {
    }

    public static function getName(): string
    {
        return self::NAME;
    }

    public static function getSupportedInputFamilies(): ?array
    {
        return [FamilyEnum::Image];
    }

    public function getOutputFamily(array $options, FamilyEnum $inputFamily): ?FamilyEnum
    {
        return FamilyEnum::Image;
    }

    public function getDocumentation(): Documentation
    {
        $treeBuilder = TransformerConfigHelper::createBaseTree(self::getName());
        $this->buildConfiguration($treeBuilder->getRootNode()->children());

        return new Documentation(
            $treeBuilder,
            <<<HEADER
            Change the dpi metadata of an image (no resampling).
            HEADER
        );
    }

    public function buildConfiguration(NodeBuilder $builder): void
    {
        // @formatter:off
        $builder
            ->arrayNode('options')
                ->children()
                    ->integerNode('dpi')
                        ->isRequired()
                        ->example('72')
                    ->end()
                ->end()
            ->end()
        ;
        // @formatter:on
    }

    public function transform(InputFileInterface $inputFile, array $options, TransformationContextInterface $context): OutputFileInterface
    {
        if (FamilyEnum::Image !== $inputFile->getFamily()) {
            throw new \InvalidArgumentException(sprintf('Module "%s" cannot take a file of family "%s" as input, only image', self::getName(), $inputFile->getFamily()->value));
        }
        $dpi = $options['dpi'];
        $this->logger->info(sprintf('Setting DPI to %s', $dpi));
        $writer = Writer::create(
            new Exiftool($this->logger)
        );
        $writer->write(
            $inputFile->getPath(),
            new MetadataBag([]),
            null,
            [$dpi, $dpi]
        );

        return new OutputFile(
            $inputFile->getPath(),
            $inputFile->getType(),
            FamilyEnum::Image,
            true
        );
    }
}
