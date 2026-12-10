<?php

declare(strict_types=1);

namespace App\Doctrine\Delete;

use Alchemy\ESBundle\Listener\DeferredIndexListener;
use App\Doctrine\Listener\CollectionListener;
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
use App\Entity\Core\File;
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
    /**
     * Each asset cascades to its attributes, renditions, file versions and links:
     * loading a whole workspace at once exhausts the worker memory.
     */
    public const int ASSET_BATCH_SIZE = 50;

    public function __construct(
        private EntityManagerInterface $em,
        private CollectionDelete $collectionDelete,
        private IndexCleaner $indexCleaner,
        private SoftDeleteToggler $softDeleteToggler,
        private CollectionListener $collectionListener,
        private AssetImportManager $assetImportManager,
        private LoggerInterface $logger,
        private AuditLogManager $auditLogManager,
    ) {
    }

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

        $this->logger->debug('Cleaning index.');
        $this->indexCleaner->removeWorkspaceFromIndex($workspaceId);

        DeferredIndexListener::disable();
        $this->softDeleteToggler->disable();
        $this->collectionListener->softDeleteEnabled = false;

        $this->em->beginTransaction();

        try {
            // A single audit entry for the whole workspace
            $purged = $this->auditLogManager->mute(fn () => $this->doDelete($workspaceId));
            $purged['workspace'] = ($purged['workspace'] ?? 1) - 1;
            $this->auditLogManager->logRaw(AuditLogActionEnum::ObjectDeleted, Workspace::class, $workspaceId, $workspaceName, $workspaceId, array_filter([
                'purged' => array_filter($purged),
            ]));
            $this->em->flush();
            $this->em->commit();
        } catch (\Throwable $e) {
            $this->em->rollback();
            throw $e;
        } finally {
            DeferredIndexListener::enable();
            $this->softDeleteToggler->enable();
            $this->collectionListener->softDeleteEnabled = true;
        }
    }

    private function doDelete(string $workspaceId): void
    {
        // first, delete story collections to avoid "collection not found" later
        $storyCollections = $this->em->getRepository(Collection::class)
            ->createQueryBuilder('c')
            ->select('c.id')
            ->andWhere('c.workspace = :ws')
            ->andWhere('c.storyAsset IS NOT NULL')
            ->setParameter('ws', $workspaceId)
            ->getQuery()
            ->toIterable();

        foreach ($storyCollections as $c) {
            $this->logger->debug(sprintf('Deleting story collection (%s).', $c['id']));
            $this->collectionDelete->deleteCollection((string) $c['id'], true);
        }

        $collections = $this->em->getRepository(Collection::class)
            ->createQueryBuilder('t')
            ->select('t.id, t.name')
            ->andWhere('t.parent IS NULL')
            ->andWhere('t.workspace = :ws')
            ->setParameter('ws', $workspaceId)
            ->getQuery()
            ->toIterable();

        foreach ($collections as $c) {
            $this->logger->debug(sprintf('Deleting collection "%s" (%s).', $c['name'] ?: '', $c['id']));
            $this->collectionDelete->deleteCollection((string) $c['id'], true);
        }

        $this->deleteAssets($workspaceId);
        $this->deleteDependencies(RenditionDefinition::class, $workspaceId);
        $this->deleteDependencies(RenditionPolicy::class, $workspaceId);
        $this->deleteDependencies(AssetDataTemplate::class, $workspaceId);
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

        $nFiles = $this->em->getRepository(File::class)
            ->createQueryBuilder('t')
            ->select('COUNT(t.id)')
            ->andWhere('t.workspace = :ws')
            ->setParameter('ws', $workspaceId)
            ->getQuery()
            ->getSingleScalarResult();

        $files = $this->em->getRepository(File::class)
            ->createQueryBuilder('t')
            ->select('t.id')
            ->andWhere('t.workspace = :ws')
            ->setParameter('ws', $workspaceId)
            ->getQuery()
            ->toIterable();

        $this->logger->debug(sprintf('Deleting %d Files', $nFiles));
        foreach ($files as $file) {
            $f = $this->em->find(File::class, $file['id']);
            $this->em->remove($f);
            $this->em->flush();
        }

        $workspace = $this->em->find(Workspace::class, $workspaceId);
        $this->logger->debug('Deleting workspace.');
        $this->em->remove($workspace);
        $this->em->flush();
    }

    private function deleteAssets(string $workspaceId): void
    {
        $this->logger->debug('Deleting Asset(s)');

        $lastId = null;
        do {
            $queryBuilder = $this->em->getRepository(Asset::class)
                ->createQueryBuilder('t')
                ->select('t.id')
                ->andWhere('t.workspace = :ws')
                ->setParameter('ws', $workspaceId)
                ->orderBy('t.id', 'ASC')
                ->setMaxResults(self::ASSET_BATCH_SIZE);
            if (null !== $lastId) {
                // Keyset pagination: never loops on a row that a batch did not remove
                $queryBuilder
                    ->andWhere('t.id > :lastId')
                    ->setParameter('lastId', $lastId);
            }
            $ids = array_map(
                static fn (array $row): string => (string) $row['id'],
                $queryBuilder->getQuery()->getArrayResult(),
            );

            foreach ($ids as $id) {
                $asset = $this->em->find(Asset::class, $id);
                if ($asset instanceof Asset) {
                    $this->em->remove($asset);
                }
            }
            $this->em->flush();
            $this->em->clear();

            $lastId = end($ids) ?: null;
        } while (self::ASSET_BATCH_SIZE === count($ids));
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
