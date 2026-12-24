<?php

declare(strict_types=1);

namespace App\Doctrine\Delete;

use Alchemy\ESBundle\Indexer\Operation;
use Alchemy\ESBundle\Indexer\SearchIndexer;
use Alchemy\ESBundle\Listener\DeferredIndexListener;
use Alchemy\MessengerBundle\Listener\PostFlushStack;
use App\Doctrine\Listener\CollectionListener;
use App\Elasticsearch\IndexCleaner;
use App\Entity\Core\Asset;
use App\Entity\Core\Collection;
use App\Entity\Core\CollectionAsset;
use App\Entity\Template\AssetDataTemplate;
use App\Model\AuditLogActionEnum;
use App\Service\Log\AuditLogManager;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

final readonly class CollectionDelete
{
    public function __construct(
        private EntityManagerInterface $em,
        private IndexCleaner $indexCleaner,
        private CollectionListener $collectionListener,
        private PostFlushStack $postFlushStack,
        private LoggerInterface $logger,
        private AuditLogManager $auditLogManager,
        private SearchIndexer $searchIndexer,
    ) {
    }

    /**
     * @param string|null $reason why the collection is deleted, when not on request (e.g. "trash_retention")
     */
    public function deleteCollection(string $collectionId, bool $isChildProcess = false, ?string $reason = null): void
    {
        if (!$isChildProcess) {
            $collection = $this->em->find(Collection::class, $collectionId);
            if (!$collection instanceof Collection) {
                $this->logger->warning('Collection not found for deletion', ['collectionId' => $collectionId]);

                return;
            }
            if (null === $collection->getDeletedAt()) {
                $this->logger->warning('Collection is not marked as deleted', ['collectionId' => $collectionId]);

                return;
            }

            $label = $this->auditLogManager->resolveLabel($collection);
            $workspaceId = $collection->getWorkspaceId();

            DeferredIndexListener::disable();
            $this->collectionListener->softDeleteEnabled = false;

            $this->em->beginTransaction();
            try {
                // A single audit entry for the whole branch
                $purged = $this->auditLogManager->mute(fn () => $this->doDelete($collectionId));
                $purged['collection'] = ($purged['collection'] ?? 1) - 1;
                $this->auditLogManager->logRaw(AuditLogActionEnum::ObjectDeleted, Collection::class, $collectionId, $label, $workspaceId, array_filter([
                    'purged' => array_filter($purged),
                    'reason' => $reason,
                ]));
                $this->em->flush();
                $this->em->commit();
            } catch (\Throwable $e) {
                $this->em->rollback();
                throw $e;
            } finally {
                DeferredIndexListener::enable();
                $this->collectionListener->softDeleteEnabled = true;
            }
        } else {
            $this->doDelete($collectionId);
        }
    }

    private function doDelete(string $collectionId): void
    {
        $children = $this->em->getRepository(Collection::class)
            ->createQueryBuilder('t')
            ->select('t.id')
            ->andWhere('t.parent = :c')
            ->setParameter('c', $collectionId)
            ->getQuery()
            ->toIterable();

        foreach ($children as $c) {
            $this->doDelete((string) $c['id']);
            $this->em->clear();
        }

        $collection = $this->em->find(Collection::class, $collectionId);
        if (!$collection instanceof Collection) {
            // Already removed (concurrent deletion or replayed job): nothing left to do.
            $this->logger->notice(sprintf('Collection "%s" not found for deletion, skipping', $collectionId));

            return;
        }

        if ($collection->isStory()) {
            $storyAsset = $collection->getStoryAsset();
            $storyAsset->setStoryCollection(null);
            $this->em->remove($storyAsset);
            $collection->setStoryAsset(null);
            $this->em->persist($collection);
            $this->em->flush();
        }

        $assets = $this->em->getRepository(Asset::class)
            ->createQueryBuilder('t')
            ->select('t.id')
            ->andWhere('t.referenceCollection = :c')
            ->setParameter('c', $collectionId)
            ->getQuery()
            ->toIterable();

        foreach ($assets as $a) {
            $asset = $this->em->find(Asset::class, $a['id']);
            if (null !== $asset->getStoryCollection()) {
                $this->doDelete($asset->getStoryCollection()->getId());
                $asset = $this->em->find(Asset::class, $a['id']);
                if (null === $asset) {
                    continue;
                }
            }
            $this->em->remove($asset);
            $this->em->flush();
            $this->em->clear();
        }

        $this->deleteDependencies(AssetDataTemplate::class, $collectionId);

        // The links are deleted in a single query, without reindexing the linked assets
        $linkedAssetIds = array_map(fn (array $row): string => (string) $row['id'], $this->em->createQueryBuilder()
            ->select('IDENTITY(ca.asset) AS id')
            ->from(CollectionAsset::class, 'ca')
            ->andWhere('ca.collection = :c')
            ->setParameter('c', $collectionId)
            ->getQuery()
            ->getArrayResult());
        $this->em->createQueryBuilder()
            ->delete(CollectionAsset::class, 'ca')
            ->andWhere('ca.collection = :c')
            ->setParameter('c', $collectionId)
            ->getQuery()
            ->execute();

        $collection = $this->em->find(Collection::class, $collectionId);
        if ($collection instanceof Collection) {
            $this->em->remove($collection);
            $this->em->flush();
        }

        $this->postFlushStack->addCallback(function () use ($collectionId, $linkedAssetIds): void {
            $this->indexCleaner->removeCollectionFromIndex($collectionId);
            // An asset purged later in the branch is removed from the index by the indexer
            foreach (array_chunk($linkedAssetIds, 1000) as $ids) {
                $this->searchIndexer->scheduleObjectsIndex(Asset::class, $ids, Operation::Upsert);
            }
        });
    }

    /**
     * @param class-string $entityClass
     */
    private function deleteDependencies(string $entityClass, string $collectionId): void
    {
        $items = $this->em->getRepository($entityClass)->findBy([
            'collection' => $collectionId,
        ]);
        foreach ($items as $item) {
            $this->em->remove($item);
        }
        $this->em->flush();
        $this->em->clear();
    }
}
