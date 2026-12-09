<?php

declare(strict_types=1);

namespace App\File;

use Alchemy\Workflow\WorkflowOrchestrator;
use App\Entity\Core\Asset;
use App\Entity\Integration\WorkspaceIntegration;
use App\Entity\Workflow\WorkflowState;
use App\Integration\IntegrationManager;
use App\Integration\WorkflowHelper;
use App\Service\Workflow\Event\AssetIngestWorkflowEvent;
use Doctrine\ORM\EntityManagerInterface;

/**
 * The ingest workflow of an asset: its latest run, the jobs an integration
 * adds to it, and a new run.
 */
final readonly class IngestWorkflowLocator
{
    public function __construct(
        private EntityManagerInterface $em,
        private WorkflowOrchestrator $workflowOrchestrator,
        private IntegrationManager $integrationManager,
    ) {
    }

    public function findLatestIngestWorkflow(Asset $asset): ?WorkflowState
    {
        return $this->em->createQueryBuilder()
            ->select('w')
            ->from(WorkflowState::class, 'w')
            ->andWhere('w.asset = :asset')
            ->andWhere('w.name = :name')
            ->setParameter('asset', $asset->getId())
            ->setParameter('name', AssetIngestWorkflowEvent::getWorkflowName($asset->getWorkspaceId()))
            ->orderBy('w.startedAt', 'DESC')
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }

    /**
     * @param string $integrationName IntegrationInterface::getName() of the integration
     *
     * @return string[] IDs of the jobs of the enabled integrations of this kind in the workspace ingest workflow
     */
    public function getIntegrationJobIds(Asset $asset, string $integrationName): array
    {
        $workspaceIntegrations = $this->em->getRepository(WorkspaceIntegration::class)->findBy([
            'workspace' => $asset->getWorkspaceId(),
            'integration' => $integrationName,
            'enabled' => true,
        ]);

        return array_map(
            fn (WorkspaceIntegration $workspaceIntegration): string => WorkflowHelper::getJobIdPrefix(
                $this->integrationManager->getIntegrationConfiguration($workspaceIntegration)
            ),
            $workspaceIntegrations
        );
    }

    public function dispatchIngest(Asset $asset): void
    {
        $this->workflowOrchestrator->dispatchEvent(
            AssetIngestWorkflowEvent::createEvent($asset),
            [
                WorkflowState::INITIATOR_ID => $asset->getOwnerId(),
            ]
        );
    }
}
