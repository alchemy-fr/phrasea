<?php

declare(strict_types=1);

namespace App\Integration\Ai\BrandCompliance;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use Alchemy\CoreBundle\Util\LocaleUtil;
use Alchemy\CoreBundle\Util\UuidUtil;
use Alchemy\Workflow\Model\Workflow;
use App\Attribute\Type\EntityAttributeType;
use App\Attribute\Type\KeywordAttributeType;
use App\Attribute\Type\NumberAttributeType;
use App\Attribute\Type\TextAttributeType;
use App\Consumer\MessageDeduplication;
use App\Consumer\WorkerQueue;
use App\Entity\Core\Asset;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Integration\IntegrationData;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\AbstractIntegration;
use App\Integration\Action\FileUserActionsTrait;
use App\Integration\Ai\BrandCompliance\Message\BrandComplianceCheckAsset;
use App\Integration\Ai\Llm\LlmConfigTrait;
use App\Integration\Ai\RenditionNeedsTrait;
use App\Integration\Config\ConfigWidget;
use App\Integration\Config\RenditionConfigNormalizerTrait;
use App\Integration\FilterNeedIntegrationInterface;
use App\Integration\IntegrationCategory;
use App\Integration\IntegrationConfig;
use App\Integration\IntegrationContext;
use App\Integration\UserActionsIntegrationInterface;
use App\Integration\WorkflowHelper;
use App\Integration\WorkflowIntegrationInterface;
use App\Repository\Core\AttributeDefinitionRepository;
use App\Security\Voter\AbstractVoter;
use App\Service\Asset\AssetImageFileResolver;
use App\Service\Storage\RenditionManager;
use App\Service\Workflow\Event\AssetIngestWorkflowEvent;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Checks the assets against the rules of a brand with a multimodal LLM: the model judges each rule,
 * the score and the verdict are computed from its answers, the report is shown in the asset view
 * and the score, the verdict and the failed rules may be written in attributes.
 */
#[AsTaggedItem(index: self::NAME)]
class AiBrandComplianceIntegration extends AbstractIntegration implements WorkflowIntegrationInterface, UserActionsIntegrationInterface, FilterNeedIntegrationInterface
{
    use FileUserActionsTrait;
    use LlmConfigTrait;
    use RenditionConfigNormalizerTrait;
    use RenditionNeedsTrait;

    public const string NAME = 'ai.brand_compliance';

    private const string ACTION_ANALYZE = 'analyze';
    private const string ACTION_DELETE = 'delete';

    final public const string DEFAULT_SYSTEM_PROMPT = 'You are the brand compliance auditor of a digital asset library. Check the assets against the brand guidelines given as rules, factually and strictly, from what is visible in the image and from the data given. Compare with the reference images of the brand when there are some. Do not assume what cannot be seen.';
    final public const int DEFAULT_MAX_IMAGE_BYTES = 5 * 1024 * 1024;
    final public const int DEFAULT_MAX_CONTEXT_LENGTH = 20000;
    final public const int DEFAULT_MAX_TOKENS = 4096;
    final public const int DEFAULT_PASS_THRESHOLD = 80;

    private const int MAX_RULES = 50;
    private const int MAX_REFERENCE_ASSETS = 5;

    private const array TERM_ATTRIBUTE_TYPES = [
        TextAttributeType::NAME,
        KeywordAttributeType::NAME,
        EntityAttributeType::NAME,
    ];

    public function __construct(
        private readonly MessageBusInterface $bus,
        private readonly RenditionManager $renditionManager,
        private readonly AssetImageFileResolver $assetImageFileResolver,
        private readonly AttributeDefinitionRepository $attributeDefinitionRepository,
    ) {
    }

    public static function getName(): string
    {
        return self::NAME;
    }

    public static function getDisplayName(): string
    {
        return 'AI brand compliance (LLM)';
    }

    public function buildConfiguration(NodeBuilder $builder): void
    {
        $this->appendLlmNodes($builder, self::DEFAULT_MAX_TOKENS);

        $builder
            ->arrayNode('rules')
                ->isRequired()
                ->requiresAtLeastOneElement()
                ->info(sprintf('Rules of the brand the assets are checked against (%d at most), each one judged by the model: passed, failed or not applicable to the asset', self::MAX_RULES))
                ->arrayPrototype()
                    ->children()
                        ->scalarNode('name')
                            ->isRequired()
                            ->cannotBeEmpty()
                            ->info('Short name of the rule, shown in the report and written in the attribute of the failed rules')
                            ->example('Logo integrity')
                        ->end()
                        ->scalarNode('instruction')
                            ->isRequired()
                            ->cannotBeEmpty()
                            ->info('What the model checks')
                            ->example('The logo must be fully visible, never cropped or distorted')
                        ->end()
                        ->integerNode('weight')
                            ->defaultValue(1)
                            ->min(1)
                            ->max(10)
                            ->info('Weight of the rule in the score')
                        ->end()
                        ->booleanNode('blocking')
                            ->defaultFalse()
                            ->info('A failure makes the asset non-compliant whatever its score')
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->arrayNode('referenceAssets')
                ->info(sprintf('Assets of the workspace whose image shows the brand to the model (official logo, compliant examples), %d at most', self::MAX_REFERENCE_ASSETS))
                ->arrayPrototype()
                    ->children()
                        ->scalarNode('assetId')
                            ->isRequired()
                            ->cannotBeEmpty()
                            ->info('ID of the asset')
                        ->end()
                        ->scalarNode('label')
                            ->defaultNull()
                            ->info('What the image shows, told to the model')
                            ->example('Official logo')
                        ->end()
                    ->end()
                ->end()
            ->end()
            ->scalarNode('systemPrompt')
                ->defaultValue(self::DEFAULT_SYSTEM_PROMPT)
                ->cannotBeEmpty()
                ->info('General instructions of the model; each rule adds its own instruction')
            ->end()
            ->scalarNode('language')
                ->defaultNull()
                ->info('Language of the explanations (the first locale of the workspace by default, "en" without locale)')
                ->attribute(ConfigWidget::ATTR_WIDGET, ConfigWidget::Language->value)
            ->end()
            ->arrayNode('contextAttributes')
                ->info('Slugs of the attributes whose values are given to the model (e.g. the caption or the text of the asset, for the rules about the tone or the legal mentions)')
                ->scalarPrototype()
                    ->attribute(ConfigWidget::ATTR_WIDGET, ConfigWidget::Attribute->value)
                ->end()
            ->end()
            ->integerNode('maxContextLength')
                ->defaultValue(self::DEFAULT_MAX_CONTEXT_LENGTH)
                ->min(1000)
                ->info('Characters of the context values sent at most (the text is cut beyond)')
            ->end()
            ->scalarNode('rendition')
                ->defaultNull()
                ->info('Rendition sent as the image of the asset and of the reference assets. When it is not an image (document, video) or not built, the thumbnail is sent instead.')
                ->attribute(ConfigWidget::ATTR_WIDGET, ConfigWidget::Rendition->value)
            ->end()
            ->integerNode('maxImageBytes')
                ->defaultValue(self::DEFAULT_MAX_IMAGE_BYTES)
                ->min(1024)
                ->info('Bytes of each image sent at most (a larger image is not sent)')
            ->end()
            ->integerNode('passThreshold')
                ->defaultValue(self::DEFAULT_PASS_THRESHOLD)
                ->min(0)
                ->max(100)
                ->info('Minimum score (0 to 100) of a compliant asset')
            ->end()
            ->scalarNode('scoreAttribute')
                ->defaultNull()
                ->info('Slug of a "number" attribute receiving the score (removed when no rule applies)')
                ->attribute(ConfigWidget::ATTR_WIDGET, ConfigWidget::Attribute->value)
                ->attribute(ConfigWidget::ATTR_WIDGET_OPTIONS, ['type' => NumberAttributeType::NAME])
            ->end()
            ->scalarNode('verdictAttribute')
                ->defaultNull()
                ->info('Slug of a "text", "keyword" or "entity" attribute receiving the verdict: "compliant", "non_compliant" or "not_applicable" (for an "entity" attribute, the entity of the list whose value is the verdict)')
                ->attribute(ConfigWidget::ATTR_WIDGET, ConfigWidget::Attribute->value)
            ->end()
            ->scalarNode('failedRulesAttribute')
                ->defaultNull()
                ->info('Slug of a multi-valued "text", "keyword" or "entity" attribute receiving the names of the failed rules')
                ->attribute(ConfigWidget::ATTR_WIDGET, ConfigWidget::Attribute->value)
                ->attribute(ConfigWidget::ATTR_WIDGET_OPTIONS, ['multiple' => true])
            ->end()
            ->booleanNode('processIncoming')
                ->defaultFalse()
                ->info('Check all incoming assets automatically (each one is a paid call to the provider)')
            ->end()
        ;

        $builder->append($this->createBudgetLimitConfigNode(true, 100, '1 day'));
    }

    #[\Override]
    public function validateConfiguration(IntegrationConfig $config): void
    {
        $workspaceId = $config->getWorkspaceId();
        if (null === $workspaceId) {
            throw new InvalidConfigurationException('The AI brand compliance requires a workspace');
        }

        $this->validateLlmConfiguration($config);

        $rules = array_values($config['rules'] ?? []);
        if (count($rules) > self::MAX_RULES) {
            throw self::createConfigException('rules', sprintf('%d rules at most', self::MAX_RULES));
        }
        $names = [];
        foreach ($rules as $i => $rule) {
            $name = mb_strtolower(trim((string) $rule['name']));
            if ('' === $name) {
                throw self::createConfigException(sprintf('rules.%d.name', $i), 'The name of the rule cannot be empty');
            }
            if (isset($names[$name])) {
                throw self::createConfigException(sprintf('rules.%d.name', $i), sprintf('Another rule is named "%s"', trim((string) $rule['name'])));
            }
            $names[$name] = true;
            if ('' === trim((string) $rule['instruction'])) {
                throw self::createConfigException(sprintf('rules.%d.instruction', $i), 'The instruction of the rule cannot be empty');
            }
        }

        $references = array_values($config['referenceAssets'] ?? []);
        if (count($references) > self::MAX_REFERENCE_ASSETS) {
            throw self::createConfigException('referenceAssets', sprintf('%d reference assets at most', self::MAX_REFERENCE_ASSETS));
        }
        $referenceIds = array_map(static fn (array $reference): string => trim((string) $reference['assetId']), $references);
        $referenceAssets = DoctrineUtil::getIndexFromIds($this->em->getRepository(Asset::class), array_values(array_filter($referenceIds, UuidUtil::isValid(...))));
        foreach ($referenceIds as $i => $assetId) {
            $asset = $referenceAssets[$assetId] ?? null;
            if (!$asset instanceof Asset || $asset->isDeleted() || $asset->getWorkspaceId() !== $workspaceId) {
                throw self::createConfigException(sprintf('referenceAssets.%d.assetId', $i), sprintf('Asset "%s" not found in the workspace', $assetId));
            }
        }

        foreach ($config['contextAttributes'] ?? [] as $i => $slug) {
            if (null === $this->attributeDefinitionRepository->getAttributeDefinitionBySlug($workspaceId, (string) $slug)) {
                throw self::createConfigException(sprintf('contextAttributes.%d', $i), sprintf('Attribute "%s" not found in the workspace', $slug));
            }
        }

        $targets = [];
        foreach ([
            'scoreAttribute' => [[NumberAttributeType::NAME], false],
            'verdictAttribute' => [self::TERM_ATTRIBUTE_TYPES, false],
            'failedRulesAttribute' => [self::TERM_ATTRIBUTE_TYPES, true],
        ] as $key => [$types, $multiple]) {
            $slug = $config[$key] ?? null;
            if (!is_string($slug) || '' === trim($slug)) {
                continue;
            }
            $definition = $this->attributeDefinitionRepository->getAttributeDefinitionBySlug($workspaceId, $slug);
            if (null === $definition) {
                throw self::createConfigException($key, sprintf('Attribute "%s" not found in the workspace', $slug));
            }
            self::validateTargetDefinition($key, $definition, $types, $multiple);
            if (isset($targets[$definition->getId()])) {
                throw self::createConfigException($key, sprintf('Attribute "%s" is already the target of "%s"', $slug, $targets[$definition->getId()]));
            }
            $targets[$definition->getId()] = $key;
        }

        $language = $config['language'];
        if (is_string($language) && '' !== $language) {
            $locales = array_map(LocaleUtil::normalizeLocale(...), $config->getWorkspaceIntegration()->getWorkspace()->getEnabledLocales());
            if ([] !== $locales && !in_array(LocaleUtil::normalizeLocale($language), $locales, true)) {
                throw self::createConfigException('language', sprintf('Language "%s" is not a locale of the workspace (%s)', $language, implode(', ', $locales)));
            }
        }

        $rendition = $config['rendition'] ?? null;
        if (!empty($rendition)) {
            try {
                $this->renditionManager->getRenditionDefinitionByName($workspaceId, (string) $rendition);
            } catch (\InvalidArgumentException $e) {
                throw self::createConfigException('rendition', sprintf('Rendition "%s" not found in the workspace', $config->getClientValue('rendition')), $e);
            }
        }
    }

    /**
     * @param string[] $types
     */
    private static function validateTargetDefinition(string $key, AttributeDefinition $definition, array $types, bool $multiple): void
    {
        $slug = $definition->getSlug();
        if (!in_array($definition->getType(), $types, true)) {
            throw self::createConfigException($key, sprintf('Attribute "%s" must be of type %s', $slug, implode(', ', array_map(static fn (string $type): string => '"'.$type.'"', $types))));
        }
        if ($multiple && !$definition->isMultiple()) {
            throw self::createConfigException($key, sprintf('Attribute "%s" must be multi-valued', $slug));
        }
        if (!$multiple && $definition->isMultiple()) {
            throw self::createConfigException($key, sprintf('Attribute "%s" must be single-valued', $slug));
        }
        if ($definition->isTranslatable()) {
            throw self::createConfigException($key, sprintf('Attribute "%s" must not be translatable', $slug));
        }
        if (EntityAttributeType::NAME === $definition->getType() && null === $definition->getEntityList()) {
            throw self::createConfigException($key, sprintf('Attribute "%s" has no entity list', $slug));
        }
    }

    public function getWorkflowJobDefinitions(IntegrationConfig $config, Workflow $workflow): iterable
    {
        if (!$config['processIncoming'] || !$workflow->getOn()->hasEventName(AssetIngestWorkflowEvent::EVENT)) {
            return [];
        }

        yield WorkflowHelper::createIntegrationJob(
            $config,
            BrandComplianceCheckAction::class,
            queue: WorkerQueue::HEAVY_LOW,
        );
    }

    public function handleUserAction(string $action, Request $request, IntegrationConfig $config): ?Response
    {
        match ($action) {
            self::ACTION_ANALYZE => $this->analyze($request, $config),
            self::ACTION_DELETE => $this->deleteReport($request, $config),
            default => throw new \InvalidArgumentException(sprintf('Unsupported action "%s"', $action)),
        };

        return null;
    }

    private function analyze(Request $request, IntegrationConfig $config): void
    {
        $file = $this->getProcessableFile($request);

        $assetId = $request->request->get('assetId');
        if (null === $assetId || '' === $assetId) {
            throw new BadRequestHttpException('Missing "assetId"');
        }
        $asset = DoctrineUtil::findReference($this->em, Asset::class, (string) $assetId, 'assetId');
        $this->denyAccessUnlessGranted(AbstractVoter::EDIT, $asset);
        if ($asset->getWorkspaceId() !== $file->getWorkspaceId() || $asset->getWorkspaceId() !== $config->getWorkspaceId()) {
            throw new BadRequestHttpException(sprintf('File "%s" and Asset "%s" are not from the workspace of the integration', $file->getId(), $asset->getId()));
        }

        $this->bus->dispatch(MessageDeduplication::untilHandled(new BrandComplianceCheckAsset(
            $asset->getId(),
            $file->getId(),
            $config->getIntegrationId(),
        )));
    }

    /**
     * Removes the report shown in the panel; the values written in the attributes stay.
     */
    private function deleteReport(Request $request, IntegrationConfig $config): void
    {
        $file = $this->getFile($request);
        $data = $this->integrationDataManager->getData($config->getWorkspaceIntegration(), null, $file, BrandComplianceChecker::DATA_REPORT);
        if ($data instanceof IntegrationData) {
            $this->em->remove($data);
            $this->em->flush();
        }
    }

    #[\Override]
    public function resolveClientConfiguration(WorkspaceIntegration $workspaceIntegration, IntegrationConfig $config): array
    {
        return [
            'provider' => $config['provider'],
            'model' => $config->getClientValue('model'),
            'passThreshold' => $config['passThreshold'],
            'rules' => array_values(array_map(static fn (array $rule): string => (string) $rule['name'], $config['rules'] ?? [])),
        ];
    }

    protected function getRenditionConfigPaths(): array
    {
        return ['rendition'];
    }

    public static function getCategories(): array
    {
        return [
            IntegrationCategory::Ai,
            IntegrationCategory::Processing,
        ];
    }

    #[\Override]
    public function getSupportedContexts(): array
    {
        return [IntegrationContext::AssetView];
    }
}
