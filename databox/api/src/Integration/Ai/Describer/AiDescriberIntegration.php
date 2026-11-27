<?php

declare(strict_types=1);

namespace App\Integration\Ai\Describer;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use Alchemy\CoreBundle\Util\LocaleUtil;
use Alchemy\CoreBundle\Util\UuidUtil;
use Alchemy\Workflow\Model\Job;
use Alchemy\Workflow\Model\Workflow;
use App\Consumer\MessageDeduplication;
use App\Consumer\WorkerQueue;
use App\Entity\Core\Asset;
use App\Entity\Integration\IntegrationData;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\AbstractIntegration;
use App\Integration\Action\FileUserActionsTrait;
use App\Integration\Ai\Describer\Llm\LlmProvider;
use App\Integration\Ai\Describer\Message\AiDescribeAsset;
use App\Integration\Config\ConfigWidget;
use App\Integration\Config\RenditionConfigNormalizerTrait;
use App\Integration\Core\Rendition\RenditionIntegration;
use App\Integration\FilterNeedIntegrationInterface;
use App\Integration\IntegrationCategory;
use App\Integration\IntegrationConfig;
use App\Integration\IntegrationContext;
use App\Integration\UserActionsIntegrationInterface;
use App\Integration\WorkflowHelper;
use App\Integration\WorkflowIntegrationInterface;
use App\Notification\EntityDisableNotifyableException;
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
 * Fills the attributes having an AI prompt with a multimodal LLM, from the image and the context
 * values of the asset: a single structured call per asset.
 */
#[AsTaggedItem(index: self::NAME)]
class AiDescriberIntegration extends AbstractIntegration implements WorkflowIntegrationInterface, UserActionsIntegrationInterface, FilterNeedIntegrationInterface
{
    use FileUserActionsTrait;
    use RenditionConfigNormalizerTrait;

    public const string NAME = 'ai.describer';

    private const string ACTION_ANALYZE = 'analyze';
    private const string ACTION_DELETE = 'delete';

    final public const string DEFAULT_SYSTEM_PROMPT = 'You are the cataloguing assistant of a digital asset library. Describe the assets factually and concisely, from what is visible in the image and from the data given. Do not invent: when something cannot be determined, leave the field empty.';
    final public const int DEFAULT_MAX_IMAGE_BYTES = 5 * 1024 * 1024;
    final public const int DEFAULT_MAX_CONTEXT_LENGTH = 20000;
    final public const int DEFAULT_MAX_TOKENS = 4096;
    final public const int DEFAULT_TIMEOUT = 120;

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
        return 'AI describer (LLM)';
    }

    public function buildConfiguration(NodeBuilder $builder): void
    {
        $builder
            ->enumNode('provider')
                ->values(LlmProvider::ALL)
                ->isRequired()
                ->info('API of the model: "openai_compatible" for any other server of the OpenAI Chat Completions API (vLLM, LM Studio…)')
            ->end()
            ->scalarNode('baseUrl')
                ->defaultNull()
                ->info('Base URL of the Chat Completions API, overriding the default one of the provider (required for "openai_compatible", not for "anthropic"). A server of the private network must be listed in INTEGRATION_PRIVATE_ORIGINS.')
                ->example('http://ollama:11434/v1')
                ->attribute(ConfigWidget::ATTR_URL, true)
            ->end()
            ->scalarNode('apiKey')
                ->defaultNull()
                ->info('API key of the provider (not required for "ollama" and "openai_compatible")')
                ->attribute(ConfigWidget::ATTR_SECRET, true)
            ->end()
            ->scalarNode('model')
                ->isRequired()
                ->cannotBeEmpty()
                ->info('A multimodal model of the provider')
                ->example(['claude-opus-5-5', 'gpt-5', 'llama3.2-vision', 'mistral-medium-latest'])
            ->end()
            ->scalarNode('systemPrompt')
                ->defaultValue(self::DEFAULT_SYSTEM_PROMPT)
                ->cannotBeEmpty()
                ->info('General instructions of the model; each attribute adds its own AI prompt')
            ->end()
            ->scalarNode('language')
                ->defaultNull()
                ->info('Language of the attributes that are not translatable (the first locale of the workspace by default, "en" without locale)')
                ->attribute(ConfigWidget::ATTR_WIDGET, ConfigWidget::Language->value)
            ->end()
            ->arrayNode('attributes')
                ->info('Slugs of the attributes to fill, every attribute having an AI prompt when empty')
                ->scalarPrototype()
                    ->attribute(ConfigWidget::ATTR_WIDGET, ConfigWidget::Attribute->value)
                ->end()
            ->end()
            ->arrayNode('contextAttributes')
                ->info('Slugs of the attributes whose values are given to the model as context (e.g. the text extracted from a document)')
                ->scalarPrototype()
                    ->attribute(ConfigWidget::ATTR_WIDGET, ConfigWidget::Attribute->value)
                ->end()
            ->end()
            ->enumNode('applyMode')
                ->values(DescriptionWriter::APPLY_MODES)
                ->defaultValue(DescriptionWriter::APPLY_REVIEW)
                ->info('"review": the values are suggestions, applied once accepted by an editor of the attributes (asset view); "direct": the values are written as values of the asset')
            ->end()
            ->enumNode('overwrite')
                ->values(DescriptionWriter::OVERWRITE_POLICIES)
                ->defaultValue(DescriptionWriter::OVERWRITE_MACHINE)
                ->info('"machine": fills the empty values and replaces the ones written before by this integration, "empty": only fills the empty values, "all": replaces any value, a human one included. In "review" mode, whether a value is suggested: the values of the asset are only replaced once a suggestion is accepted')
            ->end()
            ->booleanNode('createEntities')
                ->defaultFalse()
                ->info('Add the new terms answered by the model to the entity lists allowing new values')
            ->end()
            ->scalarNode('rendition')
                ->defaultNull()
                ->info('Rendition sent as the image. When it is not an image (document, video) or not built, the thumbnail is sent instead.')
                ->attribute(ConfigWidget::ATTR_WIDGET, ConfigWidget::Rendition->value)
            ->end()
            ->booleanNode('sendImage')
                ->defaultTrue()
                ->info('Send the image of the asset to the model')
            ->end()
            ->integerNode('maxImageBytes')
                ->defaultValue(self::DEFAULT_MAX_IMAGE_BYTES)
                ->min(1024)
                ->info('Bytes of the image sent at most (a larger image is not sent)')
            ->end()
            ->integerNode('maxContextLength')
                ->defaultValue(self::DEFAULT_MAX_CONTEXT_LENGTH)
                ->min(1000)
                ->info('Characters of the context values sent at most (the text is cut beyond)')
            ->end()
            ->integerNode('maxTokens')
                ->defaultValue(self::DEFAULT_MAX_TOKENS)
                ->min(256)
                ->info('Tokens the model may answer at most')
            ->end()
            ->integerNode('timeout')
                ->defaultValue(self::DEFAULT_TIMEOUT)
                ->min(10)
                ->info('Seconds the provider may take to answer')
            ->end()
            ->booleanNode('processIncoming')
                ->defaultFalse()
                ->info('Describe all incoming assets automatically (each one is a paid call to the provider)')
            ->end()
        ;

        $builder->append($this->createBudgetLimitConfigNode(true, 100, '1 day'));
    }

    #[\Override]
    public function validateConfiguration(IntegrationConfig $config): void
    {
        $workspaceId = $config->getWorkspaceId();
        if (null === $workspaceId) {
            throw new InvalidConfigurationException('The AI describer requires a workspace');
        }

        $provider = (string) $config['provider'];
        $baseUrl = $config->getClientValue('baseUrl');
        $hasBaseUrl = is_string($baseUrl) && '' !== trim($baseUrl);
        if ($hasBaseUrl && !LlmProvider::acceptsBaseUrl($provider)) {
            throw self::createConfigException('baseUrl', sprintf('The provider "%s" takes no base URL', $provider));
        }
        if (!$hasBaseUrl && LlmProvider::requiresBaseUrl($provider)) {
            throw self::createConfigException('baseUrl', sprintf('The provider "%s" requires a base URL', $provider));
        }
        if ($hasBaseUrl && !self::isHttpUrl(trim($baseUrl))) {
            throw self::createConfigException('baseUrl', 'The base URL must be an http(s) URL');
        }

        $apiKey = $config->getClientValue('apiKey');
        if (LlmProvider::requiresApiKey($provider) && (!is_string($apiKey) || '' === trim($apiKey))) {
            throw self::createConfigException('apiKey', sprintf('The provider "%s" requires an API key', $provider));
        }

        foreach (['attributes', 'contextAttributes'] as $key) {
            foreach ($config[$key] ?? [] as $i => $slug) {
                if (null === $this->attributeDefinitionRepository->getAttributeDefinitionBySlug($workspaceId, (string) $slug)) {
                    throw self::createConfigException(sprintf('%s.%d', $key, $i), sprintf('Attribute "%s" not found in the workspace', $slug));
                }
            }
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

    private static function isHttpUrl(string $url): bool
    {
        $scheme = parse_url($url, PHP_URL_SCHEME);

        return false !== filter_var($url, FILTER_VALIDATE_URL)
            && in_array(is_string($scheme) ? strtolower($scheme) : null, ['http', 'https'], true);
    }

    private static function createConfigException(string $path, string $message, ?\Throwable $previous = null): InvalidConfigurationException
    {
        $e = new InvalidConfigurationException($message, 0, $previous);
        $e->setPath('root.'.$path);

        return $e;
    }

    public function getWorkflowJobDefinitions(IntegrationConfig $config, Workflow $workflow): iterable
    {
        if (!$config['processIncoming'] || !$workflow->getOn()->hasEventName(AssetIngestWorkflowEvent::EVENT)) {
            return [];
        }

        yield WorkflowHelper::createIntegrationJob(
            $config,
            AiDescribeAction::class,
            queue: WorkerQueue::HEAVY_LOW,
        );
    }

    public function getNeededJobs(IntegrationConfig $config, IntegrationConfig $neededIntegrationConfig, Job $job): ?array
    {
        if (!$neededIntegrationConfig->getIntegration() instanceof RenditionIntegration) {
            return null;
        }

        $definitionIds = [];
        $rendition = $config['rendition'] ?? null;
        if (!empty($rendition)) {
            try {
                $definitionIds[] = $this->renditionManager
                    ->getRenditionDefinitionByName($neededIntegrationConfig->getWorkspaceId(), (string) $rendition)
                    ->getId();
            } catch (\InvalidArgumentException $e) {
                throw new EntityDisableNotifyableException($config->getWorkspaceIntegration(), sprintf('Rendition "%s" not found', $rendition), sprintf('Rendition "%s" not found in workspace "%s"', $rendition, $neededIntegrationConfig->getWorkspaceIntegration()->getWorkspace()->getName()), $e->getCode(), $e);
            }
        }

        // The thumbnail is the fallback of a rendition that is not an image (document, video)
        $definitionIds = array_unique([
            ...$definitionIds,
            ...$this->assetImageFileResolver->getFallbackRenditionDefinitionIds($neededIntegrationConfig->getWorkspaceId()),
        ]);
        if ([] === $definitionIds) {
            return null;
        }

        return array_values(array_map(
            static fn (string $definitionId): string => RenditionIntegration::getJobId($neededIntegrationConfig, $definitionId),
            $definitionIds,
        ));
    }

    public function handleUserAction(string $action, Request $request, IntegrationConfig $config): ?Response
    {
        match ($action) {
            self::ACTION_ANALYZE => $this->analyze($request, $config),
            self::ACTION_DELETE => $this->deleteResult($request, $config),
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
        $asset = DoctrineUtil::findStrict($this->em, Asset::class, UuidUtil::assertValid((string) $assetId, 'assetId'), throw404: true);
        $this->denyAccessUnlessGranted(AbstractVoter::EDIT, $asset);
        if ($asset->getWorkspaceId() !== $file->getWorkspaceId() || $asset->getWorkspaceId() !== $config->getWorkspaceId()) {
            throw new BadRequestHttpException(sprintf('File "%s" and Asset "%s" are not from the workspace of the integration', $file->getId(), $asset->getId()));
        }

        $this->bus->dispatch(MessageDeduplication::untilHandled(new AiDescribeAsset(
            $asset->getId(),
            $file->getId(),
            $config->getIntegrationId(),
        )));
    }

    /**
     * Removes the result shown in the panel; the values written stay.
     */
    private function deleteResult(Request $request, IntegrationConfig $config): void
    {
        $file = $this->getFile($request);
        $data = $this->integrationDataManager->getData($config->getWorkspaceIntegration(), null, $file, AssetDescriber::DATA_RESULT);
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
