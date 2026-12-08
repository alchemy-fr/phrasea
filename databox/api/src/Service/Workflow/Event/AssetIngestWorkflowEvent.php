<?php

declare(strict_types=1);

namespace App\Service\Workflow\Event;

use Alchemy\Workflow\Event\WorkflowEvent;
use App\Entity\Core\Asset;

final class AssetIngestWorkflowEvent
{
    final public const string EVENT = 'asset_ingest';

    /**
     * Name of the root workflow (config/workflows/asset-ingest.yaml). The run
     * of a given workspace is named "<root>:<workspaceId>" (see IntegrationWorkflowRepository).
     */
    final public const string WORKFLOW_NAME = 'asset-ingest';

    /**
     * Whether the source file was to be imported when the run was triggered.
     * Frozen in the event: the run definition is reloaded at each step, while
     * the source stops being pending once imported.
     */
    final public const string IMPORT_SOURCE_INPUT = 'importSource';

    public static function createEvent(Asset $asset): WorkflowEvent
    {
        return new WorkflowEvent(
            self::EVENT,
            [
                'assetId' => $asset->getId(),
                'workspaceId' => $asset->getWorkspaceId(),
                self::IMPORT_SOURCE_INPUT => true === $asset->getSource()?->isImportPending(),
            ]
        );
    }

    /**
     * Runs triggered without the input (before it existed) keep the import job.
     */
    public static function isImportSourceRequired(?WorkflowEvent $event): bool
    {
        $inputs = $event?->getInputs();

        return null === $inputs
            || !$inputs->offsetExists(self::IMPORT_SOURCE_INPUT)
            || false !== $inputs[self::IMPORT_SOURCE_INPUT];
    }

    public static function getWorkflowName(string $workspaceId): string
    {
        return self::WORKFLOW_NAME.':'.$workspaceId;
    }
}
