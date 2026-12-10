<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Import;

use Alchemy\StorageBundle\Storage\FileStorageManager;
use App\Api\Mapper\Input\AssetInputMapper;
use App\Automation\UserContextSwitcher;
use App\Entity\Core\Asset;
use App\Entity\Core\AssetImport;
use App\Entity\Core\File;
use App\Integration\Core\RemoteInbox\RemoteFileTransfer;
use App\Integration\Core\RemoteInbox\RemoteInboxConnector;
use App\Integration\Core\RemoteInbox\RemoteInboxEntryOutcome;
use App\Integration\Core\RemoteInbox\RemoteInboxIntegration;
use App\Integration\IntegrationManager;
use App\Model\AssetImportStatusEnum;
use App\Service\Import\ApiInputPersister;
use App\Service\Import\AssetImportInputFactory;
use App\Service\Import\AssetImportProgress;
use App\Service\Import\Exception\InvalidImportEntryException;
use App\Service\Import\ImportEntryNormalizer;
use App\Service\Import\ImportErrorRecorder;
use App\Service\Storage\FileManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

/**
 * Creates the asset of an entry as POST /assets would, as the import initiator.
 *
 * An entry never fails the message: its error is recorded instead, so that the import
 * always completes. Only the transfer of a remote inbox file fails it while the server may
 * come back (see RemoteInboxConnector::isTransient()), for Messenger to retry it.
 *
 * @phpstan-import-type ImportEntry from ImportEntryNormalizer
 */
#[AsMessageHandler]
final readonly class ImportAssetEntryHandler
{
    /**
     * The retries of a transfer from a remote inbox, within those of Messenger (3 by default).
     */
    private const int MAX_TRANSIENT_RETRIES = 3;

    public function __construct(
        private EntityManagerInterface $em,
        private UserContextSwitcher $userContextSwitcher,
        private AssetImportInputFactory $inputFactory,
        private ApiInputPersister $apiInputPersister,
        private AssetImportProgress $progress,
        private ImportErrorRecorder $errorRecorder,
        private IntegrationManager $integrationManager,
        private RemoteInboxConnector $remoteInboxConnector,
        private RemoteFileTransfer $remoteFileTransfer,
        private RemoteInboxEntryOutcome $remoteInboxOutcome,
        private FileManager $fileManager,
        private FileStorageManager $storageManager,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ImportAssetEntry $message, int $retryCount = 0): void
    {
        $import = $this->em->find(AssetImport::class, $message->importId);
        if (!$import instanceof AssetImport || !$this->isRunning($message->importId)) {
            // Deleted or failed: drop the entry silently
            return;
        }

        $this->importEntry($import, $message, $retryCount);

        $this->progress->finalizeIfComplete($message->importId);
    }

    private function importEntry(AssetImport $import, ImportAssetEntry $message, int $retryCount): void
    {
        $importId = $import->getId();
        $workspaceId = $import->getWorkspaceId();
        $ownerId = $import->getOwnerId();
        $entry = $message->entry;
        $key = $entry['key'] ?? null;
        $remotePath = $entry['remotePath'] ?? null;
        $sourceFile = null;
        // The connection of the transfer also settles the file
        $filesystem = null;

        try {
            if (null !== $key && $this->keyExists($workspaceId, $key)) {
                $this->progress->increment($importId, AssetImportProgress::SKIPPED);
                $this->settleRemote($importId, $remotePath, null, null);

                return;
            }

            if (null !== $remotePath) {
                $filesystem = $this->createRemoteFilesystem($import);
                $sourceFile = $this->transferRemoteFile($filesystem, $import, $entry, $remotePath);
            }

            $this->userContextSwitcher->runAs($ownerId, function () use ($import, $entry, $message, $ownerId, $sourceFile): void {
                $input = $this->inputFactory->create($import, $entry, $message->collectionId, $ownerId);
                $this->apiInputPersister->create(Asset::class, $input, array_filter([
                    AssetInputMapper::CONTEXT_CREATE_ONLY => true,
                    AssetInputMapper::CONTEXT_SOURCE_FILE => $sourceFile,
                ]));
            });
        } catch (UniqueConstraintViolationException $e) {
            $this->errorRecorder->recoverEntityManager();
            $this->discardStoredFile($sourceFile);
            if (null !== $key && $this->keyExists($workspaceId, $key)) {
                // Created by a concurrent entry since the check
                $this->progress->increment($importId, AssetImportProgress::SKIPPED);
                $this->settleRemote($importId, $remotePath, null, $filesystem);

                return;
            }

            $this->settleRemote($importId, $remotePath, $this->errorRecorder->recordFailure($importId, $message->line, $key, $e), $filesystem);

            return;
        } catch (\Throwable $e) {
            $this->discardStoredFile($sourceFile);
            if (null !== $remotePath && $retryCount < self::MAX_TRANSIENT_RETRIES && RemoteInboxConnector::isTransient($e)) {
                throw $e;
            }
            if (null !== $remotePath && null !== $serverError = RemoteInboxConnector::getServerError($e)) {
                $e = new InvalidImportEntryException($serverError, 0, $e);
            }

            $this->settleRemote($importId, $remotePath, $this->errorRecorder->recordFailure($importId, $message->line, $key, $e), $filesystem);

            return;
        }

        $this->progress->increment($importId, AssetImportProgress::CREATED);
        $this->settleRemote($importId, $remotePath, null, $filesystem);
    }

    private function createRemoteFilesystem(AssetImport $import): FilesystemOperator
    {
        $integration = $import->getIntegration();
        if (null === $integration || RemoteInboxIntegration::NAME !== $integration->getIntegration()) {
            throw new InvalidImportEntryException('"remotePath" is only read from a remote inbox');
        }

        return $this->remoteInboxConnector->createFilesystem($this->integrationManager->getIntegrationConfiguration($integration));
    }

    /**
     * @param ImportEntry $entry
     */
    private function transferRemoteFile(FilesystemOperator $filesystem, AssetImport $import, array $entry, string $remotePath): File
    {
        if (!$filesystem->fileExists($remotePath)) {
            throw new InvalidImportEntryException(sprintf('File "%s" not found on the server', $remotePath));
        }

        return $this->remoteFileTransfer->transfer(
            $filesystem,
            $remotePath,
            $import->getWorkspace(),
            $entry['checksum'] ?? null,
            $entry['sourceName'] ?? null,
            $entry['sourceType'] ?? null,
        );
    }

    private function settleRemote(string $importId, ?string $remotePath, ?string $error, ?FilesystemOperator $filesystem): void
    {
        if (null === $remotePath) {
            return;
        }

        if (null === $error) {
            $this->remoteInboxOutcome->succeed($importId, $remotePath, $filesystem);
        } else {
            $this->remoteInboxOutcome->fail($importId, $remotePath, $error, $filesystem);
        }
    }

    /**
     * The transferred file whose asset could not be created: its stored bytes would be orphans.
     */
    private function discardStoredFile(?File $file): void
    {
        if (null === $file) {
            return;
        }

        $path = $file->getPath();
        try {
            if (null !== $this->em->getConnection()->fetchOne('SELECT id FROM file WHERE id = :id', ['id' => $file->getId()])
                || $this->fileManager->isPathReferenced($path)
            ) {
                return;
            }
            $this->storageManager->delete($path);
        } catch (\Throwable $e) {
            $this->logger->warning(sprintf('Cannot delete the orphan file "%s": %s', $path, $e->getMessage()), [
                'exception' => $e,
            ]);
        }
    }

    /**
     * Read from the database: the import entity may be outdated in the identity map.
     */
    private function isRunning(string $importId): bool
    {
        $status = $this->em->createQueryBuilder()
            ->select('t.status')
            ->from(AssetImport::class, 't')
            ->andWhere('t.id = :id')
            ->setParameter('id', $importId)
            ->getQuery()
            ->getSingleScalarResult();

        return in_array(AssetImportStatusEnum::tryFrom((int) $status), [
            AssetImportStatusEnum::Dispatching,
            AssetImportStatusEnum::Processing,
        ], true);
    }

    private function keyExists(string $workspaceId, string $key): bool
    {
        return null !== $this->em->createQueryBuilder()
            ->select('a.id')
            ->from(Asset::class, 'a')
            ->andWhere('a.workspace = :ws')
            ->andWhere('a.key = :key')
            ->setParameter('ws', $workspaceId)
            ->setParameter('key', $key)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();
    }
}
