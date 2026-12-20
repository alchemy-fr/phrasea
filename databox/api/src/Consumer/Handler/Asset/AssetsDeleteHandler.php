<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Asset;

use Alchemy\CoreBundle\Util\DoctrineUtil;
use Alchemy\ESBundle\Listener\DeferredIndexListener;
use App\Consumer\Handler\Collection\CollectionsMoveToTrash;
use App\Consumer\Handler\File\ReevaluateFileAnalyses;
use App\Doctrine\Delete\AssetDelete;
use App\Elasticsearch\ElasticSearchClient;
use App\Entity\Core\Asset;
use App\Entity\Core\CollectionAsset;
use App\Repository\Core\FileDuplicateRepository;
use App\Service\Asset\AssetDeletionScheduler;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
readonly class AssetsDeleteHandler
{
    public function __construct(
        private EntityManagerInterface $em,
        private MessageBusInterface $bus,
        private ElasticSearchClient $elasticSearchClient,
        private AssetDelete $assetDelete,
        private FileDuplicateRepository $fileDuplicateRepository,
        private AssetDeletionScheduler $assetDeletionScheduler,
    ) {
    }

    public function __invoke(AssetsDelete $message): void
    {
        if (!empty($message->getCollections())) {
            $assetCollections = $this->em->getRepository(CollectionAsset::class)
                ->findBy(['asset' => $message->getIds(), 'collection' => $message->getCollections()]);
            foreach ($assetCollections as $assetCollection) {
                if ($assetCollection->getAsset()->getReferenceCollectionId() !== $assetCollection->getCollection()->getId()) {
                    $this->em->remove($assetCollection);
                }
            }
            $this->em->flush();

            return;
        }

        try {
            if ($message->isHardDelete()) {
                $this->assetDelete->deleteAssets($message->getIds());
            } else {
                $this->trashAssets($message->getIds());
            }
        } catch (\Throwable $e) {
            // The index may already show these assets as deleted: it goes back to what the database holds
            $this->assetDeletionScheduler->scheduleReindex($message->getIds());

            throw $e;
        }
    }

    /**
     * @param string[] $ids
     */
    private function trashAssets(array $ids): void
    {
        /** @var Asset[] $assets */
        $assets = DoctrineUtil::iterateIds($this->em->getRepository(Asset::class), $ids);
        DeferredIndexListener::disable();
        $collections = [];
        $sourceFileIds = [];
        try {
            foreach ($assets as $asset) {
                if ($asset->getStoryCollection()) {
                    $collections[$asset->getStoryCollection()->getId()] = true;
                }
                if (null !== $asset->getSource()) {
                    $sourceFileIds[$asset->getSource()->getId()] = true;
                }
                $asset->setDeletedAt(new \DateTimeImmutable());
                $this->em->persist($asset);
            }
            $this->em->flush();
        } finally {
            DeferredIndexListener::enable();
        }

        if (!empty($collections)) {
            $this->bus->dispatch(new CollectionsMoveToTrash(array_keys($collections)));
        }

        // Trashed assets' source files no longer count as duplicates: re-evaluate the analyses referencing them.
        $ownerFileIds = $this->fileDuplicateRepository->findOwnerFileIdsByDuplicateFileIds(array_keys($sourceFileIds));
        if (!empty($ownerFileIds)) {
            $this->bus->dispatch(new ReevaluateFileAnalyses($ownerFileIds));
        }

        $this->elasticSearchClient->updateByQuery(
            'asset',
            [
                'terms' => [
                    '_id' => $ids,
                ],
            ],
            [
                'source' => 'ctx._source.deleted=true',
                'lang' => 'painless',
            ]
        );
    }
}
