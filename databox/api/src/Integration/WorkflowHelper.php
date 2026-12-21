<?php

declare(strict_types=1);

namespace App\Integration;

use Alchemy\Workflow\Model\Job;
use Alchemy\Workflow\Model\Step;

abstract class WorkflowHelper
{
    /**
     * @param array<string, mixed> $metadata
     * @param bool                 $retryOnInterruption false for an action that must not run twice: the job fails
     *                                                  when its worker stops while running it
     */
    public static function createIntegrationJob(
        IntegrationConfig $config,
        string $action,
        ?string $idSuffix = null,
        ?string $nameSuffix = null,
        array $metadata = [],
        ?string $queue = null,
        bool $retryOnInterruption = true,
    ): Job {
        $workspaceIntegration = $config->getWorkspaceIntegration();
        $integration = $config->getIntegration();
        $id = self::getJobIdPrefix($config);
        if (!empty($idSuffix)) {
            $id .= ':'.$idSuffix;
        }
        $name = $workspaceIntegration->getName() ?: $integration::getDisplayName();
        if (!empty($nameSuffix)) {
            $name .= ' - '.$nameSuffix;
        }

        $job = new Job($id);
        $job->setMetadata($metadata);
        $job->setQueue($queue);
        $job->setRetryOnInterruption($retryOnInterruption);
        $job->setName($name);
        if (is_subclass_of($action, IfActionInterface::class)) {
            $job->setIf($action.'::evaluateIf');
        }
        $job->getWith()['integrationId'] = $workspaceIntegration->getId();

        $step = new Step('_', $name);
        $step->setUses($action);

        $job->getSteps()->append($step);

        return $job;
    }

    public static function getJobIdPrefix(IntegrationConfig $config): string
    {
        return $config->getIntegration()::getName().':'.$config->getWorkspaceIntegration()->getId();
    }
}
