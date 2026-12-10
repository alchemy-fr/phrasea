<?php

declare(strict_types=1);

namespace App\Integration\Core\ContentCheck;

use Alchemy\Workflow\Model\Workflow;
use App\Integration\AbstractIntegration;
use App\Integration\IntegrationCategory;
use App\Integration\IntegrationConfig;
use App\Integration\WorkflowHelper;
use App\Integration\WorkflowIntegrationInterface;
use App\Service\Workflow\Event\AssetIngestWorkflowEvent;
use Symfony\Component\Config\Definition\Builder\NodeBuilder;
use Symfony\Component\DependencyInjection\Attribute\AsTaggedItem;

/**
 * Checks the content of the asset source file at ingest (ContentCheckAction).
 * Only the integrations that need it wait for the check, and none of them
 * runs on a refused file.
 */
#[AsTaggedItem(index: self::NAME)]
class ContentCheckIntegration extends AbstractIntegration implements WorkflowIntegrationInterface
{
    public const string NAME = 'core.content_check';

    public function buildConfiguration(NodeBuilder $builder): void
    {
        // @formatter:off
        $builder
            ->booleanNode('fixMimeType')
                ->defaultFalse()
                ->info('Replace the MIME type of the source file with the type detected from its content, and its extension with the one of this type, instead of refusing a file declared with a type of another family.')
            ->end();
        // @formatter:on
    }

    public function getWorkflowJobDefinitions(IntegrationConfig $config, Workflow $workflow): iterable
    {
        if (!$workflow->getOn()->hasEventName(AssetIngestWorkflowEvent::EVENT)) {
            return [];
        }

        $job = WorkflowHelper::createIntegrationJob($config, ContentCheckAction::class);
        // A check that does not run (no source, condition not met) refuses nothing
        $job->setContinueOnSkip(true);
        $job->setOutputs([
            'detectedType' => '${{ steps._.outputs.detectedType }}',
            'refusal' => '${{ steps._.outputs.refusal }}',
            'correctedType' => '${{ steps._.outputs.correctedType }}',
            'skipped' => '${{ steps._.outputs.skipped }}',
        ]);

        yield $job;
    }

    public static function getDisplayName(): string
    {
        return 'Content Check';
    }

    public static function getCategories(): array
    {
        return [
            IntegrationCategory::Processing,
            IntegrationCategory::Ingest,
        ];
    }

    public static function getName(): string
    {
        return self::NAME;
    }
}
