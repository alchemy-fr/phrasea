<?php

declare(strict_types=1);

namespace App\Integration\Core\RemoteInbox;

use App\Integration\IntegrationConfig;
use League\Flysystem\FilesystemOperator;

/**
 * The directories of a remote inbox (relative to the root of the remote filesystem) and what
 * becomes of a file once settled:
 *
 * - success (imported, or already imported): moved to "<processedDir>[/<Y-m-d>]/<path>",
 *   deleted, or kept in place;
 * - failure: moved to "<failedDir>[/<Y-m-d>]/<path>" next to a "<file>.error.txt", or kept.
 *
 * "<path>" is the path relative to the incoming directory. The processed and failed directories
 * are never walked, even inside the incoming directory (the default: the incoming directory is
 * the root).
 */
final readonly class RemoteInboxLayout
{
    public const string ON_SUCCESS_MOVE = 'move';
    public const string ON_SUCCESS_DELETE = 'delete';
    public const string ON_SUCCESS_KEEP = 'keep';
    public const string ON_FAILURE_MOVE = 'move';
    public const string ON_FAILURE_KEEP = 'keep';

    public const string ERROR_SUFFIX = '.error.txt';
    public const string MANIFEST_ERRORS_SUFFIX = '.errors.csv';

    /**
     * Names never taken: hidden files, partial uploads and the error reports of the inbox.
     */
    private const string IGNORED_PATTERN = '#(^|/)\.|\.(part|tmp|filepart)$|\.error\.txt$|\.errors\.csv$#i';

    public function __construct(
        public string $incomingDir = '',
        public string $processedDir = 'processed',
        public string $failedDir = 'failed',
        public string $onSuccess = self::ON_SUCCESS_MOVE,
        public string $onFailure = self::ON_FAILURE_MOVE,
        public bool $datedSubfolders = true,
    ) {
    }

    public static function fromConfig(IntegrationConfig $config): self
    {
        return new self(
            incomingDir: self::normalizeDir($config['incomingDir'] ?? ''),
            processedDir: self::normalizeDir($config['processedDir'] ?? ''),
            failedDir: self::normalizeDir($config['failedDir'] ?? ''),
            onSuccess: (string) ($config['onSuccess'] ?? self::ON_SUCCESS_MOVE),
            onFailure: (string) ($config['onFailure'] ?? self::ON_FAILURE_MOVE),
            datedSubfolders: (bool) ($config['datedSubfolders'] ?? true),
        );
    }

    /**
     * "/a//b/" → "a/b".
     */
    public static function normalizeDir(mixed $dir): string
    {
        $segments = array_filter(
            explode('/', str_replace('\\', '/', trim((string) $dir))),
            static fn (string $segment): bool => '' !== $segment && '.' !== $segment,
        );

        return implode('/', $segments);
    }

    public static function isInside(string $path, string $dir): bool
    {
        return '' === $dir || $path === $dir || str_starts_with($path, $dir.'/');
    }

    /**
     * A directory or a file which the walk of the incoming directory never enters, whatever
     * becomes of the settled files: what was moved there before must never be taken again.
     */
    public function isExcluded(string $path): bool
    {
        return ('' !== $this->processedDir && self::isInside($path, $this->processedDir))
            || ('' !== $this->failedDir && self::isInside($path, $this->failedDir));
    }

    public function isIgnored(string $path): bool
    {
        return 1 === preg_match(self::IGNORED_PATTERN, $path);
    }

    /**
     * The path relative to the incoming directory.
     */
    public function toRelative(string $path): string
    {
        return '' === $this->incomingDir ? $path : substr($path, strlen($this->incomingDir) + 1);
    }

    public function usesFailedDir(): bool
    {
        return self::ON_FAILURE_MOVE === $this->onFailure && '' !== $this->failedDir;
    }

    /**
     * Settles a file (and its sidecars) imported or already imported.
     *
     * @param list<string> $sidecars
     *
     * @return bool whether the file left the incoming directory
     */
    public function settleSuccess(FilesystemOperator $filesystem, string $path, array $sidecars, \DateTimeImmutable $now): bool
    {
        switch ($this->onSuccess) {
            case self::ON_SUCCESS_MOVE:
                $target = $this->getTarget($this->processedDir, $path, $now);
                foreach ($sidecars as $sidecar) {
                    self::move($filesystem, $sidecar, $target.substr($sidecar, strlen($path)));
                }
                self::move($filesystem, $path, $target);

                return true;
            case self::ON_SUCCESS_DELETE:
                foreach ($sidecars as $sidecar) {
                    $filesystem->delete($sidecar);
                }
                $filesystem->delete($path);

                return true;
            default:
                return false;
        }
    }

    /**
     * Settles a refused file (and its sidecars).
     *
     * @param list<string> $sidecars
     *
     * @return string|null where the file was moved, null when kept in place
     */
    public function settleFailure(FilesystemOperator $filesystem, string $path, array $sidecars, string $error, \DateTimeImmutable $now): ?string
    {
        if (!$this->usesFailedDir()) {
            return null;
        }

        $target = $this->getTarget($this->failedDir, $path, $now);
        foreach ($sidecars as $sidecar) {
            self::move($filesystem, $sidecar, $target.substr($sidecar, strlen($path)));
        }
        self::move($filesystem, $path, $target);
        $filesystem->write($target.self::ERROR_SUFFIX, $error."\n");

        return $target;
    }

    /**
     * Puts a file moved to the failed directory back in place, its error reports deleted.
     *
     * @param list<string> $sidecars the sidecars, at their original path
     */
    public function restoreFailed(FilesystemOperator $filesystem, string $movedTo, string $path, array $sidecars): void
    {
        foreach ($sidecars as $sidecar) {
            $from = $movedTo.substr($sidecar, strlen($path));
            if ($filesystem->fileExists($from)) {
                self::move($filesystem, $from, $sidecar);
            }
        }
        if ($filesystem->fileExists($movedTo)) {
            self::move($filesystem, $movedTo, $path);
        }
        foreach ([self::ERROR_SUFFIX, self::MANIFEST_ERRORS_SUFFIX] as $suffix) {
            if ($filesystem->fileExists($movedTo.$suffix)) {
                $filesystem->delete($movedTo.$suffix);
            }
        }
    }

    public function getTarget(string $dir, string $path, \DateTimeImmutable $now): string
    {
        $parts = [$dir];
        if ($this->datedSubfolders) {
            $parts[] = $now->format('Y-m-d');
        }
        $parts[] = $this->toRelative($path);

        return implode('/', array_filter($parts, static fn (string $part): bool => '' !== $part));
    }

    private static function move(FilesystemOperator $filesystem, string $from, string $to): void
    {
        if ($filesystem->fileExists($to)) {
            $filesystem->delete($to);
        }
        $filesystem->move($from, $to);
    }
}
