<?php

declare(strict_types=1);

namespace App\Integration\Core\RemoteInbox;

use ApiPlatform\Validator\Exception\ValidationException;
use App\Entity\Core\AssetImport;
use App\Entity\Core\Collection;
use App\Entity\Integration\IntegrationData;
use App\Entity\Integration\RemoteInboxFile;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\IntegrationConfig;
use App\Integration\IntegrationDataManager;
use App\Model\AssetImportStatusEnum;
use App\Repository\Integration\RemoteInboxFileRepository;
use App\Security\Secrets\SecretKeyUnavailableException;
use App\Service\Import\AssetImportManager;
use Doctrine\ORM\EntityManagerInterface;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemException;
use League\Flysystem\FilesystemOperator;
use League\Flysystem\UnableToReadFile;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\Lock\LockFactory;

/**
 * Takes the files delivered in the incoming directory of a remote inbox into asset imports.
 *
 * A file is taken once stable: unmodified for "stableDelay" seconds, and its size unchanged
 * since the previous poll; never while an import holds it. What was taken is tracked by
 * RemoteInboxFile, so that a file kept in place is taken again only once modified.
 *
 * A manifest groups the files it lists into one import, once all of them are there (or once
 * its timeout is over: the missing ones then fail); the other files are imported together.
 * The files below the directory of a manifest still being written wait for it.
 * The fields of an entry come from, by increasing priority: the path patterns, the manifest
 * row, the sidecar files. The entries are then mapped by the import profile of the
 * integration when the import is dispatched (see ImportEntryMapper).
 */
final readonly class RemoteInboxPoller
{
    /**
     * The imports of a file (taken again after a failed dispatch or a stale import), after
     * which it fails.
     */
    public const int MAX_ATTEMPTS = 3;

    /**
     * An import still running after this delay no longer holds its files.
     */
    public const string STALE_IMPORT_DELAY = '-24 hours';

    private const int MANIFEST_MAX_SIZE = 20 * 1024 * 1024;

    private const int LOCK_TTL = 1800;

    /**
     * A queued poll not handled after this delay is deemed lost: another one may be queued.
     */
    private const string QUEUED_POLL_EXPIRY = '-1 hour';

    public function __construct(
        private EntityManagerInterface $em,
        private RemoteInboxFileRepository $repository,
        private RemoteInboxConnector $connector,
        private AssetImportManager $importManager,
        private IntegrationDataManager $integrationDataManager,
        private LockFactory $lockFactory,
        private LoggerInterface $logger,
    ) {
    }

    /**
     * Polls the inbox, unless another process polls it already.
     *
     * @param bool $retryFailed the failed files are taken again first (put back in place when
     *                          they were moved to the failed directory)
     *
     * @return array{taken: int, retried: int, busy?: bool}
     *
     * @throws RemoteInboxUnavailableException
     * @throws SecretKeyUnavailableException   in the API, when the configuration refers to a secret
     */
    public function run(IntegrationConfig $config, bool $retryFailed = false, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable();
        $integration = $config->getWorkspaceIntegration();

        try {
            $filesystem = $this->connector->createFilesystem($config);
        } catch (ValidationException|\InvalidArgumentException $e) {
            throw new RemoteInboxUnavailableException(sprintf('Invalid server configuration: %s', $e->getMessage()), 0, $e);
        }

        $lock = $this->lockFactory->createLock('remote-inbox-'.$integration->getId(), self::LOCK_TTL);
        if (!$lock->acquire()) {
            return ['taken' => 0, 'retried' => 0, 'busy' => true];
        }

        try {
            $layout = RemoteInboxLayout::fromConfig($config);
            try {
                $retried = $retryFailed ? $this->retryFailed($integration, $filesystem, $layout) : 0;
                $taken = $this->poll($config, $filesystem, $layout, $now);
            } catch (FilesystemException $e) {
                throw new RemoteInboxUnavailableException(RemoteInboxConnector::getServerError($e) ?? sprintf('Remote server error: %s', $e->getMessage()), 0, $e);
            } catch (\Throwable $e) {
                if (null !== $error = RemoteInboxConnector::getServerError($e)) {
                    throw new RemoteInboxUnavailableException($error, 0, $e);
                }

                throw $e;
            } finally {
                if ($this->em->isOpen()) {
                    $this->storeDate($integration, RemoteInboxIntegration::DATA_LAST_POLLED_AT, $now);
                }
            }

            return ['taken' => $taken, 'retried' => $retried];
        } finally {
            $lock->release();
        }
    }

    public function getLastPolledAt(WorkspaceIntegration $integration): ?\DateTimeImmutable
    {
        return $this->getDate($integration, RemoteInboxIntegration::DATA_LAST_POLLED_AT);
    }

    /**
     * A scheduled poll is waiting in the queue.
     */
    public function isPollQueued(WorkspaceIntegration $integration, \DateTimeImmutable $now): bool
    {
        $queuedAt = $this->getDate($integration, RemoteInboxIntegration::DATA_POLL_QUEUED_AT);

        return null !== $queuedAt && $queuedAt > $now->modify(self::QUEUED_POLL_EXPIRY);
    }

    public function markPollQueued(WorkspaceIntegration $integration, \DateTimeImmutable $now): void
    {
        $this->storeDate($integration, RemoteInboxIntegration::DATA_POLL_QUEUED_AT, $now);
    }

    public function clearPollQueued(WorkspaceIntegration $integration): void
    {
        if (null !== $data = $this->findData($integration, RemoteInboxIntegration::DATA_POLL_QUEUED_AT)) {
            $this->em->remove($data);
            $this->em->flush();
        }
    }

    private function poll(IntegrationConfig $config, FilesystemOperator $filesystem, RemoteInboxLayout $layout, \DateTimeImmutable $now): int
    {
        $integration = $config->getWorkspaceIntegration();
        $rows = $this->repository->findByIntegration($integration->getId());
        // Before the walk: a file refused there is moved out of the incoming directory
        $this->recover($rows, $filesystem, $layout, $now);
        $listing = $this->list($filesystem, $layout);

        $manifestPattern = trim((string) ($config['manifest']['pattern'] ?? ''));
        $sidecarEnabled = (bool) ($config['sidecar']['enabled'] ?? true);
        $include = array_values(array_map('strval', $config['include'] ?? []));
        $exclude = array_values(array_map('strval', $config['exclude'] ?? []));
        $stableDelay = (int) ($config['stableDelay'] ?? 60);

        $manifests = [];
        $dataFiles = [];
        $filtered = [];
        $sidecarsOf = [];
        foreach ($listing as $path => $_) {
            $relative = $layout->toRelative($path);
            if ('' !== $manifestPattern && PathPatternMatcher::matchesAny([$manifestPattern], $relative)) {
                $manifests[] = $path;

                continue;
            }
            if ($sidecarEnabled && null !== $main = self::getSidecarMain($path, $listing)) {
                $sidecarsOf[$main][] = $path;

                continue;
            }
            if ((!empty($include) && !PathPatternMatcher::matchesAny($include, $relative))
                || PathPatternMatcher::matchesAny($exclude, $relative)) {
                $filtered[$path] = true;

                continue;
            }
            $dataFiles[] = $path;
        }

        $tracked = array_fill_keys([...$manifests, ...$dataFiles], true);
        $candidates = [];
        foreach (array_keys($tracked) as $path) {
            [$size, $lastModified] = $listing[$path];
            $row = $rows[$path] ?? null;
            $firstSeen = false;
            if (null === $row) {
                $row = new RemoteInboxFile($integration, $path);
                $row->setObservation($size, $lastModified);
                $this->em->persist($row);
                $rows[$path] = $row;
                $firstSeen = true;
            } else {
                switch ($row->getStatus()) {
                    case RemoteInboxFile::STATUS_PROCESSING:
                        continue 2;
                    case RemoteInboxFile::STATUS_DONE:
                    case RemoteInboxFile::STATUS_FAILED:
                        // Kept in place and unchanged: already taken. Put back after a move, or
                        // modified: a new delivery at the same path.
                        if (null === $row->getMovedTo() && $row->isSameObservation($size, $lastModified)) {
                            continue 2;
                        }
                        self::reset($row);
                        $firstSeen = true;
                        break;
                }
            }

            $stable = self::isStable($row, $size, $lastModified, $firstSeen, $stableDelay, $now);
            $row->setObservation($size, $lastModified);
            if ($stable) {
                $candidates[$path] = true;
            }
        }

        // A sidecar still being written holds its file back
        foreach ($sidecarsOf as $main => $sidecars) {
            foreach ($sidecars as $sidecar) {
                $lastModified = $listing[$sidecar][1];
                if (null !== $lastModified && $lastModified > $now->getTimestamp() - $stableDelay) {
                    unset($candidates[$main]);
                }
            }
        }

        foreach ($rows as $path => $row) {
            if (isset($tracked[$path])) {
                continue;
            }
            $status = $row->getStatus();
            if (RemoteInboxFile::STATUS_PENDING === $status
                || (RemoteInboxFile::STATUS_DONE === $status && !isset($listing[$path]))
                || (RemoteInboxFile::STATUS_FAILED === $status && null === $row->getMovedTo() && !isset($listing[$path]))
            ) {
                $this->em->remove($row);
                unset($rows[$path]);
            }
        }

        $groups = [];
        $reserved = [];
        // A manifest still being written cannot be read yet, and may list any file below its
        // directory: they wait for it
        foreach ($manifests as $manifestPath) {
            if (isset($candidates[$manifestPath]) || RemoteInboxFile::STATUS_PENDING !== $rows[$manifestPath]->getStatus()) {
                continue;
            }
            $dir = dirname($manifestPath);
            $prefix = '.' === $dir ? '' : $dir.'/';
            foreach ($dataFiles as $path) {
                if (str_starts_with($path, $prefix)) {
                    $reserved[$path] = true;
                }
            }
        }
        foreach ($manifests as $manifestPath) {
            if (!isset($candidates[$manifestPath])) {
                continue;
            }
            $group = $this->readManifest($config, $filesystem, $layout, $manifestPath, $listing, $candidates, $filtered, $rows, $sidecarsOf[$manifestPath] ?? [], $reserved, $now);
            if (null !== $group) {
                $groups[] = $group;
            }
        }

        $singles = [];
        foreach ($dataFiles as $path) {
            if (isset($candidates[$path]) && !isset($reserved[$path])) {
                $singles[] = ['path' => $path, 'fields' => []];
            }
        }
        if (!empty($singles)) {
            $groups[] = ['manifest' => null, 'entries' => $singles];
        }

        $pathPatterns = array_values(array_map('strval', $config['pathPatterns'] ?? []));
        $taken = 0;
        foreach ($groups as $group) {
            $taken += $this->createImport($config, $filesystem, $layout, $group, $listing, $rows, $candidates, $filtered, $sidecarsOf, $pathPatterns, $now);
        }

        $this->em->flush();

        return $taken;
    }

    /**
     * @param array<string, array{int|null, int|null}> $listing
     * @param array<string, true>                      $candidates
     * @param array<string, true>                      $filtered   the files excluded by the include and exclude filters
     * @param array<string, RemoteInboxFile>           $rows
     * @param list<string>                             $sidecars   the sidecars of the manifest
     * @param array<string, true>                      $reserved   the files listed by a manifest, never taken alone
     *
     * @return array{manifest: string, entries: list<array{path: string|null, fields: array<string, mixed>}>}|null null while the manifest waits for its files
     */
    private function readManifest(
        IntegrationConfig $config,
        FilesystemOperator $filesystem,
        RemoteInboxLayout $layout,
        string $manifestPath,
        array $listing,
        array $candidates,
        array $filtered,
        array $rows,
        array $sidecars,
        array &$reserved,
        \DateTimeImmutable $now,
    ): ?array {
        $row = $rows[$manifestPath];
        try {
            if (($listing[$manifestPath][0] ?? 0) > self::MANIFEST_MAX_SIZE) {
                throw new \InvalidArgumentException(sprintf('The manifest exceeds %d MB', self::MANIFEST_MAX_SIZE / 1024 / 1024));
            }
            $manifestRows = ManifestReader::read($filesystem->read($manifestPath), $manifestPath, $config['manifest']['csvDelimiter'] ?? null);
        } catch (\InvalidArgumentException $e) {
            $this->failNow($filesystem, $layout, $row, $sidecars, $e->getMessage(), $now);

            return null;
        }

        $fileField = (string) ($config['manifest']['fileField'] ?? 'file');
        $stableDelay = (int) ($config['stableDelay'] ?? 60);
        $dir = dirname($manifestPath);
        $dir = '.' === $dir ? '' : $dir;

        $entries = [];
        $ready = true;
        foreach ($manifestRows as $fields) {
            $file = $fields[$fileField] ?? null;
            $path = null;
            if (is_string($file) && '' !== trim($file)) {
                $path = RemoteInboxLayout::normalizeDir(('' !== $dir ? $dir.'/' : '').$file);
                $reserved[$path] = true;
                if (isset($filtered[$path])) {
                    // Refused once the manifest is taken, but not while still being written
                    $lastModified = $listing[$path][1];
                    if (null === $lastModified || $lastModified > $now->getTimestamp() - $stableDelay) {
                        $ready = false;
                    }
                } elseif (!isset($candidates[$path])) {
                    $ready = false;
                }
            }
            $entries[] = ['path' => $path, 'fields' => $fields];
        }

        if (!$ready) {
            $timeout = max(1, (int) ($config['manifest']['timeout'] ?? 24));
            $since = $row->getCreatedAt() ?? $now;
            if ($since > $now->modify(sprintf('-%d hours', $timeout))) {
                return null;
            }
        }

        return ['manifest' => $manifestPath, 'entries' => $entries];
    }

    /**
     * @param array{manifest: string|null, entries: list<array{path: string|null, fields: array<string, mixed>}>} $group
     * @param array<string, array{int|null, int|null}>                                                            $listing
     * @param array<string, RemoteInboxFile>                                                                      $rows
     * @param array<string, true>                                                                                 $candidates
     * @param array<string, true>                                                                                 $filtered
     * @param array<string, list<string>>                                                                         $sidecarsOf
     * @param list<string>                                                                                        $pathPatterns
     *
     * @return int the files taken
     */
    private function createImport(
        IntegrationConfig $config,
        FilesystemOperator $filesystem,
        RemoteInboxLayout $layout,
        array $group,
        array $listing,
        array $rows,
        array $candidates,
        array $filtered,
        array $sidecarsOf,
        array $pathPatterns,
        \DateTimeImmutable $now,
    ): int {
        $lines = [];
        $taken = [];
        foreach ($group['entries'] as $item) {
            $path = $item['path'];
            $fields = $item['fields'];
            if (null === $path) {
                unset($fields['remotePath']);
                $lines[] = $fields;

                continue;
            }

            $sidecars = $sidecarsOf[$path] ?? [];
            if (isset($filtered[$path])) {
                // Never taken alone: it would stay in the incoming directory
                $row = $rows[$path] ?? null;
                if (null === $row) {
                    $row = new RemoteInboxFile($config->getWorkspaceIntegration(), $path);
                    $row->setObservation(...$listing[$path]);
                    $this->em->persist($row);
                }
                $this->failNow($filesystem, $layout, $row, $sidecars, 'Excluded by the "include" and "exclude" filters of the integration', $now);

                continue;
            }

            $row = isset($candidates[$path]) ? ($rows[$path] ?? null) : null;
            try {
                $entry = $this->buildEntry($filesystem, $layout, $path, $fields, $sidecars, $pathPatterns);
            } catch (\InvalidArgumentException|UnableToReadFile $e) {
                // A sidecar which cannot be read refuses its file, unless the server itself fails
                if (null !== RemoteInboxConnector::getServerError($e)) {
                    throw $e;
                }
                if (null !== $row) {
                    $this->failNow($filesystem, $layout, $row, $sidecars, $e->getMessage(), $now);
                }

                continue;
            }

            $lines[] = $entry;
            if (null !== $row) {
                $row->setSidecars($sidecars);
                $taken[] = $row;
            }
        }

        $manifestRow = null !== $group['manifest'] ? $rows[$group['manifest']] : null;
        $manifestRow?->setSidecars($sidecarsOf[$group['manifest']] ?? []);
        if (empty($lines)) {
            if (null !== $manifestRow) {
                $this->settleManifestNow($filesystem, $layout, $manifestRow, $now);
            }

            return 0;
        }

        $integration = $config->getWorkspaceIntegration();
        $workspace = $integration->getWorkspace();
        $content = implode("\n", array_map(
            static fn (array $line): string => json_encode($line, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            $lines,
        ))."\n";

        $collection = null;
        $collectionId = $config['collectionId'] ?? null;
        if (is_string($collectionId) && Uuid::isValid($collectionId)) {
            $collection = $this->em->find(Collection::class, $collectionId);
        }

        $sourcePath = $this->importManager->storeContent($workspace, AssetImport::FORMAT_NDJSON, $content);
        $import = $this->importManager->createImport(
            $workspace,
            AssetImport::FORMAT_NDJSON,
            $sourcePath,
            $integration->getOwnerId(),
            collection: $collection,
            privacy: $config['privacy'] ?? null,
            originalName: null !== $group['manifest']
                ? $layout->toRelative($group['manifest'])
                : sprintf('inbox-%s.ndjson', $now->format('Y-m-d-His')),
            integration: $integration,
        );

        foreach ($taken as $row) {
            self::take($row, $import);
        }
        if (null !== $manifestRow) {
            self::take($manifestRow, $import);
            $manifestRow->setManifest(true);
        }

        return count($taken);
    }

    /**
     * @param array<string, mixed> $fields       the fields of the manifest row
     * @param list<string>         $sidecars
     * @param list<string>         $pathPatterns
     *
     * @return array<string, mixed>
     *
     * @throws \InvalidArgumentException when a sidecar is invalid
     * @throws UnableToReadFile          when a sidecar cannot be read
     */
    private function buildEntry(FilesystemOperator $filesystem, RemoteInboxLayout $layout, string $path, array $fields, array $sidecars, array $pathPatterns): array
    {
        $entry = array_merge(PathPatternMatcher::extract($pathPatterns, $layout->toRelative($path)), $fields);

        foreach (SidecarReader::getExtensions() as $extension) {
            foreach ($sidecars as $sidecar) {
                // Told apart case-insensitively, as getSidecarMain() does
                if ('.'.$extension === strtolower(substr($sidecar, strlen($path)))) {
                    $entry = array_merge($entry, SidecarReader::read($extension, $filesystem->read($sidecar)));
                }
            }
        }

        $entry['remotePath'] = $path;

        return $entry;
    }

    /**
     * The files of an import which failed or never ends are taken again, up to MAX_ATTEMPTS.
     *
     * @param array<string, RemoteInboxFile> $rows
     */
    private function recover(array $rows, FilesystemOperator $filesystem, RemoteInboxLayout $layout, \DateTimeImmutable $now): void
    {
        $staleBefore = $now->modify(self::STALE_IMPORT_DELAY);
        foreach ($rows as $row) {
            if (RemoteInboxFile::STATUS_PROCESSING !== $row->getStatus()) {
                continue;
            }

            $import = $row->getImport();
            if (null !== $import
                && AssetImportStatusEnum::Failed !== $import->getStatus()
                && $import->getCreatedAt() > $staleBefore
            ) {
                continue;
            }

            $row->setAttempts($row->getAttempts() + 1);
            if ($row->getAttempts() > self::MAX_ATTEMPTS) {
                $this->failNow($filesystem, $layout, $row, $row->getSidecars(), sprintf('Not imported after %d attempts%s', self::MAX_ATTEMPTS, null !== $import?->getError() ? ': '.$import->getError() : ''), $now);

                continue;
            }

            $row->setStatus(RemoteInboxFile::STATUS_PENDING);
            $row->setImport(null);
        }
    }

    /**
     * @return int the failed files taken again
     */
    private function retryFailed(WorkspaceIntegration $integration, FilesystemOperator $filesystem, RemoteInboxLayout $layout): int
    {
        $retried = 0;
        foreach ($this->repository->findBy(['integration' => $integration->getId(), 'status' => RemoteInboxFile::STATUS_FAILED]) as $row) {
            if (null !== $movedTo = $row->getMovedTo()) {
                try {
                    $layout->restoreFailed($filesystem, $movedTo, $row->getPath(), $row->getSidecars());
                } catch (FilesystemException $e) {
                    $this->logger->warning(sprintf('Remote inbox "%s": cannot put "%s" back in place: %s', $integration->getId(), $movedTo, $e->getMessage()), [
                        'exception' => $e,
                    ]);

                    continue;
                }
            }

            self::reset($row);
            ++$retried;
        }
        $this->em->flush();

        return $retried;
    }

    /**
     * @param list<string> $sidecars
     */
    private function failNow(FilesystemOperator $filesystem, RemoteInboxLayout $layout, RemoteInboxFile $row, array $sidecars, string $error, \DateTimeImmutable $now): void
    {
        $movedTo = null;
        try {
            $movedTo = $layout->settleFailure($filesystem, $row->getPath(), $sidecars, $error, $now);
        } catch (FilesystemException $e) {
            $this->logger->warning(sprintf('Remote inbox: cannot move "%s" to the failed directory: %s', $row->getPath(), $e->getMessage()), [
                'exception' => $e,
            ]);
            $error .= sprintf(' (not moved: %s)', $e->getMessage());
        }

        $row->setStatus(RemoteInboxFile::STATUS_FAILED);
        $row->setError($error);
        $row->setMovedTo($movedTo);
        $row->setSidecars($sidecars);
        $row->setImport(null);
    }

    /**
     * A manifest listing nothing to import.
     */
    private function settleManifestNow(FilesystemOperator $filesystem, RemoteInboxLayout $layout, RemoteInboxFile $row, \DateTimeImmutable $now): void
    {
        $row->setManifest(true);
        $row->setStatus(RemoteInboxFile::STATUS_DONE);
        try {
            if ($layout->settleSuccess($filesystem, $row->getPath(), $row->getSidecars(), $now)) {
                $this->em->remove($row);
            }
        } catch (FilesystemException $e) {
            $row->setError(sprintf('Not moved: %s', $e->getMessage()));
        }
    }

    /**
     * Walks the incoming directory, without entering the processed and failed directories.
     *
     * @return array<string, array{int|null, int|null}> the size and modification time by path
     */
    private function list(FilesystemOperator $filesystem, RemoteInboxLayout $layout): array
    {
        $files = [];
        $directories = [$layout->incomingDir];
        while (null !== $directory = array_pop($directories)) {
            foreach ($filesystem->listContents($directory, false) as $item) {
                $path = $item->path();
                if ($layout->isExcluded($path) || $layout->isIgnored($layout->toRelative($path))) {
                    continue;
                }
                if ($item instanceof DirectoryAttributes) {
                    $directories[] = $path;
                } elseif ($item instanceof FileAttributes) {
                    $files[$path] = [$item->fileSize(), $item->lastModified()];
                }
            }
        }
        ksort($files);

        return $files;
    }

    /**
     * @param array<string, mixed> $listing
     */
    private static function getSidecarMain(string $path, array $listing): ?string
    {
        foreach (SidecarReader::getExtensions() as $extension) {
            $suffix = '.'.$extension;
            if (str_ends_with(strtolower($path), $suffix) && isset($listing[$main = substr($path, 0, -strlen($suffix))])) {
                return $main;
            }
        }

        return null;
    }

    /**
     * Unmodified for the stable delay, and the same size as at the previous poll (a file seen
     * for the first time needs its modification time).
     */
    private static function isStable(RemoteInboxFile $row, ?int $size, ?int $lastModified, bool $firstSeen, int $stableDelay, \DateTimeImmutable $now): bool
    {
        if (null !== $lastModified && $lastModified > $now->getTimestamp() - $stableDelay) {
            return false;
        }

        if ($firstSeen) {
            return null !== $lastModified;
        }

        return $row->isSameObservation($size, $lastModified);
    }

    private static function reset(RemoteInboxFile $row): void
    {
        $row->setStatus(RemoteInboxFile::STATUS_PENDING);
        $row->setImport(null);
        $row->setError(null);
        $row->setMovedTo(null);
        $row->setAttempts(0);
    }

    private static function take(RemoteInboxFile $row, AssetImport $import): void
    {
        $row->setStatus(RemoteInboxFile::STATUS_PROCESSING);
        $row->setImport($import);
        $row->setError(null);
    }

    private function getDate(WorkspaceIntegration $integration, string $name): ?\DateTimeImmutable
    {
        $value = $this->findData($integration, $name)?->getValue();
        if (!is_string($value)) {
            return null;
        }

        $date = \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $value);

        return false !== $date ? $date : null;
    }

    private function storeDate(WorkspaceIntegration $integration, string $name, \DateTimeImmutable $date): void
    {
        $data = $this->findData($integration, $name);
        if (null === $data) {
            $data = new IntegrationData();
            $data->setIntegration($integration);
            $data->setName($name);
        }
        $data->setValue($date->format(\DateTimeInterface::ATOM));

        $this->em->persist($data);
        $this->em->flush();
    }

    private function findData(WorkspaceIntegration $integration, string $name): ?IntegrationData
    {
        return $this->integrationDataManager->findOneBy([
            'integration' => $integration->getId(),
            'object' => null,
            'name' => $name,
        ]);
    }
}
