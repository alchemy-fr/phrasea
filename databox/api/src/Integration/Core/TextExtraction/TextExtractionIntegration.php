<?php

declare(strict_types=1);

namespace App\Integration\Core\TextExtraction;

use Alchemy\Workflow\Model\Workflow;
use App\Attribute\Type\TextareaAttributeType;
use App\Attribute\Type\TextAttributeType;
use App\Consumer\WorkerQueue;
use App\Integration\AbstractIntegration;
use App\Integration\Config\ConfigWidget;
use App\Integration\IntegrationCategory;
use App\Integration\IntegrationConfig;
use App\Integration\WorkflowHelper;
use App\Integration\WorkflowIntegrationInterface;
use App\Repository\Core\AttributeDefinitionRepository;
use App\Service\Workflow\Event\AssetIngestWorkflowEvent;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Extracts the text of the documents (embedded text, OCR of the scanned pages) and of the images
 * (OCR) with a self-hosted Apache Tika server, into a text attribute.
 */
#[AsTaggedItem(index: self::NAME)]
class TextExtractionIntegration extends AbstractIntegration implements WorkflowIntegrationInterface
{
    public const string NAME = 'core.text_extraction';

    final public const string VERSION = '1.0';

    final public const array DEFAULT_LANGUAGES = ['eng'];
    final public const int DEFAULT_MAX_PAGES = 50;
    final public const int DEFAULT_MAX_LENGTH = 500000;
    final public const int DEFAULT_OCR_TIMEOUT = 300;

    private const string LANGUAGE_PATTERN = '/^[a-z]{3}(_[a-z]+)?$/';

    public function __construct(
        private readonly AttributeDefinitionRepository $attributeDefinitionRepository,
    ) {
    }

    public static function getName(): string
    {
        return self::NAME;
    }

    public static function getDisplayName(): string
    {
        return 'Text extraction (OCR)';
    }

    public function buildConfiguration(NodeBuilder $builder): void
    {
        ConfigWidget::apply($builder->scalarNode('attribute'), ConfigWidget::Attribute, [
            'type' => TextareaAttributeType::NAME,
        ])
                ->isRequired()
                ->cannotBeEmpty()
                ->info('Slug of the single-valued attribute of type "textarea" (or "text") receiving the extracted text')
            ->end()
            ->scalarNode('locale')
                ->info('Locale of the value written, required when the attribute is translatable')
                ->attribute(ConfigWidget::ATTR_WIDGET, ConfigWidget::Language->value)
            ->end()
            ->arrayNode('languages')
                ->info('Tesseract codes of the languages of the text to recognize (eng, fra, deu, ita, spa…)')
                ->defaultValue(self::DEFAULT_LANGUAGES)
                ->requiresAtLeastOneElement()
                ->scalarPrototype()
                    ->validate()
                        ->ifTrue(static fn (mixed $value): bool => !is_string($value) || 1 !== preg_match(self::LANGUAGE_PATTERN, $value))
                        ->thenInvalid('Invalid Tesseract language code %s (e.g. "eng", "fra", "chi_sim")')
                    ->end()
                ->end()
            ->end()
            ->booleanNode('ocrImages')
                ->defaultTrue()
                ->info('Recognize the text of the image files too (OCR)')
            ->end()
            ->enumNode('pdfOcrStrategy')
                ->values(TikaOptions::PDF_OCR_STRATEGIES)
                ->defaultValue(TikaOptions::PDF_OCR_AUTO)
                ->info('OCR of the PDF pages: "auto" when a page has no text, "no_ocr" never, "ocr_only" always and without the embedded text, "ocr_and_text" both')
            ->end()
            ->integerNode('maxPages')
                ->defaultValue(self::DEFAULT_MAX_PAGES)
                ->min(1)
                ->info('Pages of a PDF processed (the next ones are ignored)')
            ->end()
            ->integerNode('maxLength')
                ->defaultValue(self::DEFAULT_MAX_LENGTH)
                ->min(1000)
                ->info('Characters extracted at most (the text is cut beyond)')
            ->end()
            ->integerNode('ocrTimeout')
                ->defaultValue(self::DEFAULT_OCR_TIMEOUT)
                ->min(10)
                ->info('Seconds the OCR of an image or of a page may take')
            ->end()
        ;
    }

    #[\Override]
    public function validateConfiguration(IntegrationConfig $config): void
    {
        $workspaceId = $config->getWorkspaceId();
        if (null === $workspaceId) {
            throw new InvalidConfigurationException('Text extraction requires a workspace');
        }

        $definition = $this->attributeDefinitionRepository->getAttributeDefinitionBySlug($workspaceId, (string) $config['attribute']);
        if (null === $definition) {
            throw self::createConfigException('attribute', sprintf('Attribute "%s" not found in the workspace', $config->getClientValue('attribute')));
        }
        if (!in_array($definition->getType(), [TextAttributeType::NAME, TextareaAttributeType::NAME], true)) {
            throw self::createConfigException('attribute', sprintf('Attribute "%s" must be of type "textarea" or "text"', $config->getClientValue('attribute')));
        }
        if ($definition->isMultiple()) {
            throw self::createConfigException('attribute', sprintf('Attribute "%s" must be single-valued', $config->getClientValue('attribute')));
        }
        if ($definition->isTranslatable() && empty($config['locale'])) {
            throw self::createConfigException('locale', sprintf('Attribute "%s" is translatable: the locale of the value is required', $config->getClientValue('attribute')));
        }
    }

    private static function createConfigException(string $key, string $message): InvalidConfigurationException
    {
        $e = new InvalidConfigurationException($message);
        $e->setPath('root.'.$key);

        return $e;
    }

    public function getWorkflowJobDefinitions(IntegrationConfig $config, Workflow $workflow): iterable
    {
        if (!$workflow->getOn()->hasEventName(AssetIngestWorkflowEvent::EVENT)) {
            return [];
        }

        yield WorkflowHelper::createIntegrationJob(
            $config,
            TextExtractionAction::class,
            queue: WorkerQueue::HEAVY_LOW,
        );
    }

    public static function getCategories(): array
    {
        return [
            IntegrationCategory::Processing,
        ];
    }
}
