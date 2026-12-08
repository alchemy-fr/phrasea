<?php

declare(strict_types=1);

namespace App\Integration\Ai;

use Alchemy\Workflow\Model\Job;
use App\Integration\Core\Rendition\RenditionIntegration;
use App\Integration\IntegrationConfig;
use App\Notification\EntityDisableNotifyableException;
use App\Service\Asset\AssetImageFileResolver;
use App\Service\Storage\RenditionManager;

/**
 * The jobs building the image sent to the model: the rendition of the "rendition" option and the
 * thumbnail, its fallback.
 *
 * @property RenditionManager       $renditionManager
 * @property AssetImageFileResolver $assetImageFileResolver
 */
trait RenditionNeedsTrait
{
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
}
