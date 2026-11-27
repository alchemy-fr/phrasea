<?php

declare(strict_types=1);

namespace App\Integration\Core\Similarity;

use Alchemy\Workflow\Model\Job;
use Alchemy\Workflow\Model\Workflow;
use App\Consumer\WorkerQueue;
use App\Integration\AbstractIntegration;
use App\Integration\Config\ConfigWidget;
use App\Integration\Config\RenditionConfigNormalizerTrait;
use App\Integration\Core\Rendition\RenditionIntegration;
use App\Integration\FilterNeedIntegrationInterface;
use App\Integration\IntegrationCategory;
use App\Integration\IntegrationConfig;
use App\Integration\WorkflowHelper;
use App\Integration\WorkflowIntegrationInterface;
use App\Notification\EntityDisableNotifyableException;
use App\Service\Asset\AssetImageFileResolver;
use App\Service\Storage\RenditionManager;
use App\Service\Workflow\Event\AssetIngestWorkflowEvent;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

#[AsTaggedItem(index: self::NAME)]
class SimilarityIntegration extends AbstractIntegration implements FilterNeedIntegrationInterface, WorkflowIntegrationInterface
{
    use RenditionConfigNormalizerTrait;

    public const string NAME = 'core.similarity';

    final public const string VERSION = '1.0';

    public function __construct(
        private readonly RenditionManager $renditionManager,
        private readonly AssetImageFileResolver $assetImageFileResolver,
    ) {
    }

    public static function getName(): string
    {
        return self::NAME;
    }

    public function buildConfiguration(NodeBuilder $builder): void
    {
        $builder
            ->scalarNode('rendition')
                ->isRequired()
                ->cannotBeEmpty()
                ->info('Rendition used to compute the embedding. When it is not an image (document, video), the thumbnail is used instead.')
                ->attribute(ConfigWidget::ATTR_WIDGET, ConfigWidget::Rendition->value)
            ->end()
        ;
    }

    public function getWorkflowJobDefinitions(IntegrationConfig $config, Workflow $workflow): iterable
    {
        if (!$workflow->getOn()->hasEventName(AssetIngestWorkflowEvent::EVENT)) {
            return [];
        }

        yield WorkflowHelper::createIntegrationJob(
            $config,
            SimilarityEmbedAction::class,
            queue: WorkerQueue::HEAVY_LOW,
        );
    }

    public function getNeededJobs(IntegrationConfig $config, IntegrationConfig $neededIntegrationConfig, Job $job): ?array
    {
        $rendition = $config['rendition'] ?? null;
        if (!$rendition) {
            return null;
        }

        if ($neededIntegrationConfig->getIntegration() instanceof RenditionIntegration) {
            try {
                $renditionDefinition = $this->renditionManager
                    ->getRenditionDefinitionByName($neededIntegrationConfig->getWorkspaceId(), $rendition);
            } catch (\InvalidArgumentException $e) {
                throw new EntityDisableNotifyableException($config->getWorkspaceIntegration(), sprintf('Rendition "%s" not found', $rendition), sprintf('Rendition "%s" not found in workspace "%s"', $rendition, $neededIntegrationConfig->getWorkspaceIntegration()->getWorkspace()->getName()), $e->getCode(), $e);
            }

            // The thumbnail is the fallback of a rendition that is not an image (document, video)
            $definitionIds = array_unique([
                $renditionDefinition->getId(),
                ...$this->assetImageFileResolver->getFallbackRenditionDefinitionIds($neededIntegrationConfig->getWorkspaceId()),
            ]);

            return array_values(array_map(
                static fn (string $definitionId): string => RenditionIntegration::getJobId($neededIntegrationConfig, $definitionId),
                $definitionIds,
            ));
        }

        return null;
    }

    public static function getDisplayName(): string
    {
        return 'Similarity';
    }

    protected function getRenditionConfigPaths(): array
    {
        return ['rendition'];
    }

    public static function getCategories(): array
    {
        return [
            IntegrationCategory::Ai,
        ];
    }
}
