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
     * the source stops being pending once imported. Absent means no import.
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
     * Only a run triggered with the input set to true imports the source:
     * runs triggered without it (before it existed) have no import job.
     */
    public static function hasImportSource(?WorkflowEvent $event): bool
    {
        $inputs = $event?->getInputs();

        return null !== $inputs
            && $inputs->offsetExists(self::IMPORT_SOURCE_INPUT)
            && true === $inputs[self::IMPORT_SOURCE_INPUT];
    }

    public static function getWorkflowName(string $workspaceId): string
    {
        return self::WORKFLOW_NAME.':'.$workspaceId;
    }
}
