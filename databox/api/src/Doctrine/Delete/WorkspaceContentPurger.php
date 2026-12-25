<?php

declare(strict_types=1);

namespace App\Doctrine\Delete;

use Alchemy\ESBundle\Indexer\Operation;
use Alchemy\ESBundle\Indexer\SearchIndexer;
use Alchemy\WebhookBundle\Config\EntityRegistry;
use Alchemy\WebhookBundle\Consumer\WebhookEvent;
use Alchemy\WebhookBundle\Doctrine\Listener\EntityListener;
use Alchemy\WebhookBundle\Webhook\WebhookTrigger;
use App\Consumer\Handler\File\DeleteFileFromStorage;
use App\Consumer\Handler\File\DeleteFilesIfOrphan;
use App\Consumer\Handler\File\ReevaluateFileAnalyses;
use App\Consumer\WorkerQueue;
use App\Entity\Core\Asset;
use App\Entity\Core\Collection;
use App\Entity\Core\File;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Exception\TransportException;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\TransportNamesStamp;

/**
 * Deletes what a workspace holds by the million (its assets, their files, its collections) in SQL,
 * a batch per transaction: no entity is loaded, neither the memory nor the length of a transaction
 * grows with the workspace, and a run that stops is resumed by the next one.
 *
 * The Doctrine listeners see none of these rows. What they do for an entity removed one by one and
 * still matters once the whole workspace goes is done here, for a batch at a time: the access
 * control entries, the objects of the storage, the webhooks of the assets and of the collections.
 * The search indexes are left to the caller (IndexCleaner).
 *
 * The messages of a batch leave as soon as it is committed: no method may be called within a
 * transaction, which could still roll the batch back.
 */
final readonly class WorkspaceContentPurger
{
    public const int ASSET_BATCH_SIZE = 1000;

    /**
     * Also the most ids bound to a statement: PostgreSQL takes 65535 parameters, SQLite 32766.
     */
    public const int FILE_BATCH_SIZE = 5000;

    /**
     * A DeleteFileFromStorage message checks and deletes its paths one by one.
     */
    private const int PATHS_PER_MESSAGE = 1000;

    private const int IDS_PER_MESSAGE = 1000;

    /**
     * A message of a committed batch that does not leave is lost: the transport is given the
     * time to recover (a publisher confirm times out when the broker is short of I/O).
     */
    private const int DISPATCH_ATTEMPTS = 5;

    public function __construct(
        private EntityManagerInterface $em,
        private MessageBusInterface $bus,
        private SearchIndexer $searchIndexer,
        private EntityRegistry $webhookEntityRegistry,
        private WebhookTrigger $webhookTrigger,
        private ClockInterface $clock,
        private LoggerInterface $logger,
        private int $assetBatchSize = self::ASSET_BATCH_SIZE,
        private int $fileBatchSize = self::FILE_BATCH_SIZE,
    ) {
    }

    /**
     * Deletes the assets of the workspace with everything attached to them: attribute values,
     * renditions, file versions, attachments, collection links, access control entries and the
     * files that nothing else references.
     *
     * @return int the number of assets deleted
     */
    public function purgeAssets(string $workspaceId): int
    {
        $connection = $this->getConnection();
        $webhookEvent = $this->getWebhookDeleteEvent(Asset::class);
        $count = 0;

        foreach ($this->iterateIds('asset', $workspaceId, $this->assetBatchSize) as $ids) {
            $deletedFiles = $connection->transactional(function () use ($workspaceId, $ids): array {
                $this->deleteWhereIn('attribute', 'asset_id', $ids);
                $fileIds = $this->deleteWhereIn('asset_rendition', 'asset_id', $ids, 'file_id');
                $fileIds = [...$fileIds, ...$this->deleteWhereIn('asset_file_version', 'asset_id', $ids, 'file_id')];
                $this->deleteWhereIn('asset_attachment', 'asset_id', $ids);
                $this->deleteWhereIn('collection_asset', 'asset_id', $ids);
                $this->deleteAccessControlEntries(Asset::OBJECT_TYPE, $ids);
                // What references an asset with ON DELETE CASCADE goes with it
                $fileIds = [...$fileIds, ...$this->deleteWhereIn('asset', 'id', $ids, 'source_id')];

                return $this->deleteFiles($workspaceId, array_values(array_unique(array_filter($fileIds))));
            });

            $this->dispatchFileMessages($deletedFiles);
            $this->dispatchWebhookEvents($webhookEvent, $ids);
            $count += count($ids);
        }

        return $count;
    }

    /**
     * Deletes the files of the workspace that no asset, rendition or file version references any
     * more: to be called once the assets and the other objects holding files are gone.
     *
     * @return int the number of files deleted
     */
    public function purgeFiles(string $workspaceId): int
    {
        $connection = $this->getConnection();
        $count = 0;

        foreach ($this->iterateIds('file', $workspaceId, $this->fileBatchSize) as $ids) {
            $deletedFiles = $connection->transactional(fn (): array => $this->deleteFiles($workspaceId, $ids));

            $this->dispatchFileMessages($deletedFiles);
            $count += $deletedFiles['count'];
        }

        return $count;
    }

    /**
     * Deletes the collections of the workspace, once its assets and its templates are gone.
     *
     * @return int the number of collections deleted
     */
    public function purgeCollections(string $workspaceId): int
    {
        $connection = $this->getConnection();
        $params = ['ws' => $workspaceId];

        [$collectionIds, $linkedAssetIds] = $connection->transactional(static function () use ($connection, $params): array {
            // The assets of other workspaces linked to these collections
            $linkedAssetIds = $connection->fetchFirstColumn(
                'DELETE FROM collection_asset
                WHERE collection_id IN (SELECT id FROM collection WHERE workspace_id = :ws)
                RETURNING asset_id',
                $params,
            );
            $connection->executeStatement(
                'DELETE FROM access_control_entry
                WHERE object_type = :type AND object_id IN (SELECT id FROM collection WHERE workspace_id = :ws)',
                [...$params, 'type' => Collection::OBJECT_TYPE],
            );
            // A single statement: a parent and its children pass the foreign key check together
            $collectionIds = $connection->fetchFirstColumn('DELETE FROM collection WHERE workspace_id = :ws RETURNING id', $params);

            return [$collectionIds, $linkedAssetIds];
        });

        foreach (array_chunk(array_values(array_unique($linkedAssetIds)), self::IDS_PER_MESSAGE) as $ids) {
            $this->searchIndexer->scheduleObjectsIndex(Asset::class, $ids, Operation::Upsert);
        }
        $this->dispatchWebhookEvents($this->getWebhookDeleteEvent(Collection::class), $collectionIds);

        return count($collectionIds);
    }

    private function getConnection(): Connection
    {
        $connection = $this->em->getConnection();
        if ($connection->isTransactionActive()) {
            throw new \LogicException('The content of a workspace cannot be purged within a transaction.');
        }

        return $connection;
    }

    /**
     * The ids of the rows of the workspace, a batch at a time. Each batch is read after the
     * previous one was deleted, and starts after it: a row left behind is not read twice.
     *
     * @return iterable<list<string>>
     */
    private function iterateIds(string $table, string $workspaceId, int $batchSize): iterable
    {
        $connection = $this->em->getConnection();
        $lastId = null;

        do {
            $ids = $connection->fetchFirstColumn(sprintf(
                'SELECT id FROM %s WHERE workspace_id = :ws%s ORDER BY id LIMIT %d',
                $table,
                null !== $lastId ? ' AND id > :lastId' : '',
                $batchSize,
            ), array_filter(['ws' => $workspaceId, 'lastId' => $lastId]));

            if ([] === $ids) {
                return;
            }
            $lastId = end($ids);

            yield $ids;
        } while (count($ids) === $batchSize);
    }

    /**
     * @param list<string> $ids
     *
     * @return list<string> the values of the $returning column in the deleted rows
     */
    private function deleteWhereIn(string $table, string $column, array $ids, ?string $returning = null): array
    {
        $sql = sprintf('DELETE FROM %s WHERE %s IN (:ids)', $table, $column);
        $connection = $this->em->getConnection();
        if (null === $returning) {
            $connection->executeStatement($sql, ['ids' => $ids], ['ids' => ArrayParameterType::STRING]);

            return [];
        }

        return $connection->fetchFirstColumn($sql.' RETURNING '.$returning, ['ids' => $ids], ['ids' => ArrayParameterType::STRING]);
    }

    /**
     * Deletes, among the given files, those of the workspace that no asset, rendition or file
     * version references any more (the references that do not cascade): a file shared with a
     * row deleted later goes with that row, or with purgeFiles().
     *
     * @param list<string> $fileIds
     *
     * @return array{count: int, paths: list<string>, orphanCandidates: list<string>, reevaluate: list<string>}
     */
    private function deleteFiles(string $workspaceId, array $fileIds): array
    {
        $connection = $this->em->getConnection();
        $result = ['count' => 0, 'paths' => [], 'orphanCandidates' => [], 'reevaluate' => []];

        foreach (array_chunk($fileIds, $this->fileBatchSize) as $ids) {
            $params = ['ids' => $ids, 'ws' => $workspaceId];
            $types = ['ids' => ArrayParameterType::STRING];

            // Read before the duplicate links cascade: the analyses of the files of other
            // workspaces that hold a deleted file as a duplicate
            $result['reevaluate'] = [...$result['reevaluate'], ...$connection->fetchFirstColumn(
                'SELECT DISTINCT d.file_id FROM file_duplicate d
                INNER JOIN file o ON o.id = d.file_id
                WHERE d.duplicate_file_id IN (:ids) AND o.workspace_id <> :ws',
                $params,
                $types,
            )];

            $deleted = $connection->fetchAllAssociative(
                'DELETE FROM file
                WHERE id IN (:ids) AND workspace_id = :ws
                    AND NOT EXISTS (SELECT 1 FROM asset a WHERE a.source_id = file.id)
                    AND NOT EXISTS (SELECT 1 FROM asset_rendition r WHERE r.file_id = file.id)
                    AND NOT EXISTS (SELECT 1 FROM asset_file_version v WHERE v.file_id = file.id)
                RETURNING id, path, storage, metadata_id, overridden_metadata_id, analysis_id',
                $params,
                $types,
            );
            $result['count'] += count($deleted);

            foreach ([
                'file_metadata' => 'metadata_id',
                'file_overridden_metadata' => 'overridden_metadata_id',
                'file_analysis' => 'analysis_id',
            ] as $table => $column) {
                $ownedIds = array_values(array_filter(array_column($deleted, $column)));
                if ([] !== $ownedIds) {
                    $this->deleteWhereIn($table, 'id', $ownedIds);
                }
            }

            $deletedIds = [];
            foreach ($deleted as $file) {
                $deletedIds[$file['id']] = true;
                if (File::STORAGE_S3_MAIN === $file['storage'] && '' !== trim((string) $file['path'])) {
                    $result['paths'][] = $file['path'];
                }
            }

            // The files of another workspace that a deleted asset used
            $kept = array_values(array_filter($ids, static fn (string $id): bool => !isset($deletedIds[$id])));
            if ([] !== $kept) {
                $result['orphanCandidates'] = [...$result['orphanCandidates'], ...$connection->fetchFirstColumn(
                    'SELECT id FROM file WHERE id IN (:ids) AND workspace_id <> :ws AND storage = :storage',
                    ['ids' => $kept, 'ws' => $workspaceId, 'storage' => File::STORAGE_S3_MAIN],
                    $types,
                )];
            }
        }

        return $result;
    }

    /**
     * @param array{paths: list<string>, orphanCandidates: list<string>, reevaluate: list<string>} $deletedFiles
     */
    private function dispatchFileMessages(array $deletedFiles): void
    {
        foreach (array_chunk($deletedFiles['paths'], self::PATHS_PER_MESSAGE) as $paths) {
            try {
                // Not on the transport of the interactive deletions: a workspace sends thousands of them
                $this->dispatch(new Envelope(new DeleteFileFromStorage($paths), [
                    new TransportNamesStamp([WorkerQueue::BULK]),
                ]));
            } catch (TransportException $e) {
                // Their rows are gone: nothing else tells which objects are left in the storage
                $this->logger->error('Storage objects of a purged workspace left behind: their deletion could not be dispatched', [
                    'paths' => $paths,
                    'exception' => $e,
                ]);

                throw $e;
            }
        }
        foreach (array_chunk($deletedFiles['orphanCandidates'], self::IDS_PER_MESSAGE) as $ids) {
            $this->dispatch(new DeleteFilesIfOrphan($ids));
        }
        foreach (array_chunk(array_values(array_unique($deletedFiles['reevaluate'])), self::IDS_PER_MESSAGE) as $ids) {
            $this->dispatch(new ReevaluateFileAnalyses($ids));
        }
    }

    /**
     * A message sent twice (a confirm that came too late) is harmless: its handler finds nothing left to do.
     */
    private function dispatch(object $message): void
    {
        for ($attempt = 1;; ++$attempt) {
            try {
                $this->bus->dispatch($message);

                return;
            } catch (TransportException $e) {
                if ($attempt >= self::DISPATCH_ATTEMPTS) {
                    throw $e;
                }

                $this->logger->warning('Message of a workspace purge not dispatched, trying again', [
                    'attempt' => $attempt,
                    'exception' => $e,
                ]);
                $this->clock->sleep(2 ** ($attempt - 1));
            }
        }
    }

    /**
     * @param list<string> $objectIds
     */
    private function deleteAccessControlEntries(string $objectType, array $objectIds): void
    {
        $this->em->getConnection()->executeStatement(
            'DELETE FROM access_control_entry WHERE object_type = :type AND object_id IN (:ids)',
            ['type' => $objectType, 'ids' => $objectIds],
            ['ids' => ArrayParameterType::STRING],
        );
    }

    /**
     * The "delete" webhook event of the entity, when an active webhook listens to it.
     *
     * @param class-string $entityClass
     */
    private function getWebhookDeleteEvent(string $entityClass): ?string
    {
        if (!EntityListener::$enabled) {
            return null;
        }

        $eventName = $this->webhookEntityRegistry->getConfigNodeForEvent($entityClass, EntityListener::EVENT_DELETE)['eventName'] ?? null;
        if (null === $eventName || [] === $this->webhookTrigger->getWebhooksForEvent($eventName)) {
            return null;
        }

        return $eventName;
    }

    /**
     * @param list<string> $ids
     */
    private function dispatchWebhookEvents(?string $eventName, array $ids): void
    {
        if (null === $eventName) {
            return;
        }

        foreach ($ids as $id) {
            $this->dispatch(new WebhookEvent($eventName, ['id' => $id]));
        }
    }
}
