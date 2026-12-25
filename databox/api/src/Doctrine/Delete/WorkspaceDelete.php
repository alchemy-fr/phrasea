<?php

declare(strict_types=1);

namespace App\Doctrine\Delete;

use Alchemy\ESBundle\Listener\DeferredIndexListener;
use App\Doctrine\Listener\AttributeEntityListener;
use App\Doctrine\SoftDeleteToggler;
use App\Elasticsearch\IndexCleaner;
use App\Entity\Core\AlternateUrl;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetImport;
use App\Entity\Core\AssetPolicy\AssetPolicy;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\AttributeFilterRule;
use App\Entity\Core\AttributePolicy;
use App\Entity\Core\Collection;
use App\Entity\Core\EntityList;
use App\Entity\Core\ImageSet;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\RenditionPolicy;
use App\Entity\Core\Workspace;
use App\Entity\Integration\IntegrationData;
use App\Entity\Integration\IntegrationToken;
use App\Entity\Integration\WorkspaceEnv;
use App\Entity\Integration\WorkspaceIntegration;
use App\Entity\Integration\WorkspaceSecret;
use App\Entity\Template\AssetDataTemplate;
use App\Model\AuditLogActionEnum;
use App\Service\Import\AssetImportManager;
use App\Service\Log\AuditLogManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

final readonly class WorkspaceDelete
{
    public function __construct(
        private EntityManagerInterface $em,
        private WorkspaceContentPurger $contentPurger,
        private IndexCleaner $indexCleaner,
        private SoftDeleteToggler $softDeleteToggler,
        private AttributeEntityListener $attributeEntityListener,
        private AssetImportManager $assetImportManager,
        private LoggerInterface $logger,
        private AuditLogManager $auditLogManager,
    ) {
    }

    /**
     * The workspace is purged step by step, each one committed on its own: the workspace is
     * already hidden (soft-deleted), and a run that fails or stops is resumed by the next one,
     * which only finds what is left.
     */
    public function deleteWorkspace(string $workspaceId): void
    {
        $workspace = $this->em->find(Workspace::class, $workspaceId);
        if (!$workspace instanceof Workspace) {
            $this->logger->warning('Workspace not found', ['workspaceId' => $workspaceId]);

            return;
        }
        if (null === $workspace->getDeletedAt()) {
            $this->logger->warning('Workspace is not marked as deleted', ['workspaceId' => $workspaceId]);

            return;
        }

        $workspaceName = $workspace->getName();
        // Read before the definitions are deleted: a face document only holds its definition
        $definitionIds = $this->em->getConnection()->fetchFirstColumn(
            'SELECT id FROM attribute_definition WHERE workspace_id = :ws',
            ['ws' => $workspaceId],
        );

        $this->logger->debug('Cleaning index.');
        $this->cleanIndexes($workspaceId, $definitionIds);

        DeferredIndexListener::disable();
        $this->softDeleteToggler->disable();
        // The values and the documents an entity is removed from are purged as a whole
        $attributeEntityListenerDisabled = $this->attributeEntityListener->disabled;
        $this->attributeEntityListener->disabled = true;

        try {
            $sqlPurged = [];
            // A single audit entry for the whole workspace
            $purged = $this->auditLogManager->mute(function () use ($workspaceId, &$sqlPurged): void {
                $sqlPurged = $this->purgeContent($workspaceId);
            });
            foreach ($sqlPurged as $key => $count) {
                $purged[$key] = ($purged[$key] ?? 0) + $count;
            }
            ksort($purged);

            $this->em->wrapInTransaction(function () use ($workspaceId, $workspaceName, $purged): void {
                $this->logger->debug('Deleting workspace.');
                $this->auditLogManager->mute(function () use ($workspaceId): void {
                    $this->em->remove($this->em->find(Workspace::class, $workspaceId));
                    $this->em->flush();
                });
                $this->auditLogManager->logRaw(AuditLogActionEnum::ObjectDeleted, Workspace::class, $workspaceId, $workspaceName, $workspaceId, array_filter([
                    'purged' => array_filter($purged),
                ]));
            });
        } finally {
            DeferredIndexListener::enable();
            $this->softDeleteToggler->enable();
            $this->attributeEntityListener->disabled = $attributeEntityListenerDisabled;
        }

        // What was indexed while the purge was running (a job that was still in a queue)
        $this->cleanIndexes($workspaceId, $definitionIds);
    }

    /**
     * @param string[] $definitionIds
     */
    private function cleanIndexes(string $workspaceId, array $definitionIds): void
    {
        $this->indexCleaner->removeWorkspaceFromIndex($workspaceId);
        $this->indexCleaner->removeFacesFromIndex($definitionIds);
    }

    /**
     * @return array<string, int> the number of auditable objects deleted in SQL, by object type key
     */
    private function purgeContent(string $workspaceId): array
    {
        $this->logger->debug('Deleting Asset(s)');
        $assets = $this->contentPurger->purgeAssets($workspaceId);
        $this->em->clear();

        $this->deleteDependencies(RenditionDefinition::class, $workspaceId);
        $this->deleteDependencies(RenditionPolicy::class, $workspaceId);
        $this->deleteDependencies(AssetDataTemplate::class, $workspaceId);

        $this->logger->debug('Deleting Collection(s)');
        $collections = $this->contentPurger->purgeCollections($workspaceId);

        $this->deleteDependencies(AssetPolicy::class, $workspaceId);
        $this->deleteDependencies(AttributeDefinition::class, $workspaceId);
        $this->deleteDependencies(AttributePolicy::class, $workspaceId);
        $this->deleteAssetImports($workspaceId);
        $this->deleteIntegrationChildren($workspaceId);
        $this->deleteDependencies(WorkspaceIntegration::class, $workspaceId);
        $this->deleteDependencies(WorkspaceSecret::class, $workspaceId);
        $this->deleteDependencies(WorkspaceEnv::class, $workspaceId);
        $this->deleteDependencies(AlternateUrl::class, $workspaceId);
        $this->deleteDependencies(AttributeEntity::class, $workspaceId);
        $this->deleteDependencies(EntityList::class, $workspaceId);
        $this->deleteDependencies(ImageSet::class, $workspaceId);
        $this->deleteDependencies(AttributeFilterRule::class, $workspaceId);

        $this->logger->debug('Deleting File(s)');
        $this->contentPurger->purgeFiles($workspaceId);

        return [
            AuditLogManager::getObjectTypeKey(Asset::class) => $assets,
            AuditLogManager::getObjectTypeKey(Collection::class) => $collections,
        ];
    }

    private function deleteAssetImports(string $workspaceId): void
    {
        $this->logger->debug('Deleting AssetImport(s)');

        $imports = $this->em->getRepository(AssetImport::class)->findBy([
            'workspace' => $workspaceId,
        ]);
        foreach ($imports as $import) {
            $this->assetImportManager->scheduleFileDeletion($import);
            $this->em->remove($import);
        }
        $this->em->flush();
        $this->em->clear();
    }

    private function deleteIntegrationChildren(string $workspaceId): void
    {
        foreach ([IntegrationToken::class, IntegrationData::class] as $entityClass) {
            $this->em->createQueryBuilder()
                ->delete($entityClass, 'c')
                ->andWhere('c.integration IN (
                    SELECT wi.id FROM '.WorkspaceIntegration::class.' wi WHERE wi.workspace = :ws
                )')
                ->setParameter('ws', $workspaceId)
                ->getQuery()
                ->execute();
        }
    }

    /**
     * @param class-string $entityClass
     */
    private function deleteDependencies(string $entityClass, string $workspaceId): void
    {
        $p = explode('\\', $entityClass);
        $this->logger->debug(sprintf('Deleting %s(s)', array_pop($p)));

        $items = $this->em->getRepository($entityClass)->findBy([
            'workspace' => $workspaceId,
        ]);
        foreach ($items as $item) {
            $this->em->remove($item);
        }
        $this->em->flush();
        $this->em->clear();
    }
}
