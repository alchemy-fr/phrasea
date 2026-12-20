<?php

declare(strict_types=1);

namespace App\Service\Asset;

use Alchemy\ESBundle\Indexer\Operation;
use Alchemy\ESBundle\Indexer\SearchIndexer;
use App\Consumer\Handler\Asset\AssetsDelete;
use App\Elasticsearch\ElasticSearchClient;
use App\Entity\Core\Asset;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Deletes assets on request: they are out of the searches when the method returns, and the
 * database follows in workers, by small batches independent of each other.
 *
 * The index is updated first: if Elasticsearch fails, nothing is deleted. The assets of a
 * batch that fails are indexed again, hence visible again.
 *
 * The permissions are to be checked by the caller.
 */
final readonly class AssetDeletionScheduler
{
    public const int BATCH_SIZE = 50;

    public function __construct(
        private ElasticSearchClient $elasticSearchClient,
        private MessageBusInterface $bus,
        private SearchIndexer $searchIndexer,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * @param string[] $ids
     */
    public function trash(array $ids): void
    {
        $ids = array_values(array_unique($ids));
        if ([] === $ids) {
            return;
        }

        $this->elasticSearchClient->updateByQuery(
            'asset',
            ['terms' => ['_id' => $ids]],
            [
                'source' => 'ctx._source.deleted=true',
                'lang' => 'painless',
            ],
            refresh: true,
        );

        $this->dispatchBatches($ids, hardDelete: false);
    }

    /**
     * @param string[] $ids
     */
    public function deletePermanently(array $ids): void
    {
        $ids = array_values(array_unique($ids));
        if ([] === $ids) {
            return;
        }

        $this->elasticSearchClient->deleteByQuery(
            'asset',
            ['terms' => ['_id' => $ids]],
            proceedOnConflicts: true,
            refresh: true,
        );

        $this->dispatchBatches($ids, hardDelete: true);
    }

    /**
     * Makes the index reflect the database again. Never throws: it is called while handling a
     * failure, which must not be hidden by another one.
     *
     * @param string[] $ids
     */
    public function scheduleReindex(array $ids): void
    {
        try {
            $this->searchIndexer->scheduleObjectsIndex(Asset::class, $ids, Operation::Upsert);
        } catch (\Throwable $e) {
            $this->logger->error(sprintf('Cannot index again the assets whose deletion failed: %s', $e->getMessage()), [
                'exception' => $e,
                'ids' => $ids,
            ]);
        }
    }

    /**
     * @param list<string> $ids
     */
    private function dispatchBatches(array $ids, bool $hardDelete): void
    {
        foreach (array_chunk($ids, self::BATCH_SIZE) as $i => $batch) {
            try {
                $this->bus->dispatch(new AssetsDelete($batch, hardDelete: $hardDelete));
            } catch (\Throwable $e) {
                $this->scheduleReindex(array_slice($ids, $i * self::BATCH_SIZE));

                throw $e;
            }
        }
    }
}
