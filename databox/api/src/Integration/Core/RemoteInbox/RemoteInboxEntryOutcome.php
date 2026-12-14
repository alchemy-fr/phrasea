<?php

declare(strict_types=1);

namespace App\Integration\Core\RemoteInbox;

use App\Entity\Core\AssetImport;
use App\Entity\Core\AssetImportError;
use App\Entity\Integration\RemoteInboxFile;
use App\Integration\IntegrationConfig;
use App\Integration\IntegrationManager;
use App\Model\AssetImportStatusEnum;
use App\Repository\Integration\RemoteInboxFileRepository;
use App\Service\Import\Profile\ImportProfileProvider;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\FilesystemOperator;
use Psr\Log\LoggerInterface;

/**
 * Settles the files of a remote inbox once imported (see RemoteInboxLayout): each file as soon
 * as its entry is, its manifest at the end of the import. An error moving or deleting a remote
 * file is logged and noted on the file, the import goes on.
 */
final readonly class RemoteInboxEntryOutcome
{
    public function __construct(
        private EntityManagerInterface $em,
        private RemoteInboxFileRepository $repository,
        private IntegrationManager $integrationManager,
        private RemoteInboxConnector $connector,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * The asset of the file is created, or already exists.
     *
     * @param FilesystemOperator|null $filesystem the server of the import, when already open
     */
    public function succeed(string $importId, string $remotePath, ?FilesystemOperator $filesystem = null): void
    {
        $this->settle($importId, $remotePath, null, $filesystem);
    }

    /**
     * @param FilesystemOperator|null $filesystem the server of the import, when already open
     */
    public function fail(string $importId, string $remotePath, string $error, ?FilesystemOperator $filesystem = null): void
    {
        $this->settle($importId, $remotePath, $error, $filesystem);
    }

    /**
     * The manifests of an import which completed (a failed import leaves them to the next
     * poll): a manifest succeeds when no entry failed, otherwise it fails with the errors of
     * the import, in a "<manifest>.errors.csv" next to it once moved.
     */
    public function finalize(string $importId): void
    {
        [$import, $config] = $this->load($importId);
        if (null === $import || AssetImportStatusEnum::Completed !== $import->getStatus()) {
            return;
        }

        $manifests = $this->repository->findBy(['import' => $importId, 'manifest' => true]);
        if (empty($manifests)) {
            return;
        }

        $layout = RemoteInboxLayout::fromConfig($config);
        $now = new \DateTimeImmutable();
        $filesystem = null;
        foreach ($manifests as $row) {
            if (RemoteInboxFile::STATUS_PROCESSING !== $row->getStatus()) {
                continue;
            }

            $error = $import->getFailed() > 0
                ? sprintf('%d entries failed out of %d', $import->getFailed(), (int) $import->getTotal())
                : null;
            $settleError = null;
            $left = false;
            $movedTo = null;
            try {
                $filesystem ??= $this->connector->createFilesystem($config);
                if (null === $error) {
                    $left = $layout->settleSuccess($filesystem, $row->getPath(), $row->getSidecars(), $now);
                } elseif (null !== $movedTo = $layout->settleFailure($filesystem, $row->getPath(), $row->getSidecars(), $error, $now)) {
                    $filesystem->write($movedTo.RemoteInboxLayout::MANIFEST_ERRORS_SUFFIX, $this->getErrorsCsv($importId));
                }
            } catch (\Throwable $e) {
                $settleError = $this->describeSettleError($row, $e);
            }

            $this->apply($row, $error, $settleError, $left, $movedTo);
        }

        $this->em->flush();
    }

    private function settle(string $importId, string $remotePath, ?string $error, ?FilesystemOperator $filesystem): void
    {
        [$import, $config] = $this->load($importId);
        if (null === $import) {
            return;
        }

        $row = $this->repository->findOneByPath($import->getIntegration()->getId(), $remotePath);
        if (null === $row || $row->getImport()?->getId() !== $importId || RemoteInboxFile::STATUS_PROCESSING !== $row->getStatus()) {
            // No longer held by this import (taken again by a later poll)
            return;
        }

        $layout = RemoteInboxLayout::fromConfig($config);
        $now = new \DateTimeImmutable();
        $settleError = null;
        $left = false;
        $movedTo = null;
        try {
            $filesystem ??= $this->connector->createFilesystem($config);
            if (null === $error) {
                $left = $layout->settleSuccess($filesystem, $remotePath, $row->getSidecars(), $now);
            } else {
                $movedTo = $layout->settleFailure($filesystem, $remotePath, $row->getSidecars(), $error, $now);
            }
        } catch (\Throwable $e) {
            $settleError = $this->describeSettleError($row, $e);
        }

        $this->apply($row, $error, $settleError, $left, $movedTo);
        $this->em->flush();
    }

    private function apply(RemoteInboxFile $row, ?string $error, ?string $settleError, bool $left, ?string $movedTo): void
    {
        if (null === $error) {
            if ($left) {
                // Out of the incoming directory: nothing to remember
                $this->em->remove($row);

                return;
            }

            $row->setStatus(RemoteInboxFile::STATUS_DONE);
            $row->setError($settleError);

            return;
        }

        $row->setStatus(RemoteInboxFile::STATUS_FAILED);
        $row->setError(null !== $settleError ? sprintf('%s (%s)', $error, $settleError) : $error);
        $row->setMovedTo($movedTo);
    }

    /**
     * @return array{AssetImport, IntegrationConfig}|array{null, null}
     */
    private function load(string $importId): array
    {
        $import = $this->em->find(AssetImport::class, $importId);
        if (!$import instanceof AssetImport || !ImportProfileProvider::isRemoteInboxImport($import)) {
            return [null, null];
        }

        return [$import, $this->integrationManager->getIntegrationConfiguration($import->getIntegration())];
    }

    private function describeSettleError(RemoteInboxFile $row, \Throwable $e): string
    {
        $this->logger->warning(sprintf('Remote inbox "%s": cannot settle "%s": %s', $row->getIntegration()->getId(), $row->getPath(), $e->getMessage()), [
            'exception' => $e,
        ]);

        return sprintf('Not moved: %s', RemoteInboxConnector::getServerError($e) ?? $e->getMessage());
    }

    private function getErrorsCsv(string $importId): string
    {
        $errors = $this->em->createQueryBuilder()
            ->select('e.line, e.key, e.message')
            ->from(AssetImportError::class, 'e')
            ->andWhere('e.import = :import')
            ->setParameter('import', $importId)
            ->addOrderBy('e.line', 'ASC')
            ->getQuery()
            ->toIterable();

        $stream = fopen('php://memory', 'w+');
        try {
            fputcsv($stream, ['line', 'key', 'message'], ',', '"', '');
            foreach ($errors as $error) {
                fputcsv($stream, [$error['line'], $error['key'] ?? '', $error['message']], ',', '"', '');
            }
            rewind($stream);

            return (string) stream_get_contents($stream);
        } finally {
            fclose($stream);
        }
    }
}
