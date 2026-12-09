<?php

declare(strict_types=1);

namespace App\Entity\Integration;

use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use Alchemy\CoreBundle\Entity\Traits\CreatedAtTrait;
use Alchemy\CoreBundle\Entity\Traits\UpdatedAtTrait;
use App\Entity\Core\AssetImport;
use App\Repository\Integration\RemoteInboxFileRepository;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;

/**
 * A file seen in the incoming directory of a remote inbox (core.remote_inbox): what was taken
 * is tracked here rather than by renaming the file, which may stay in place ("keep").
 *
 * - pending: seen, not taken yet (waiting to be stable, or taken again);
 * - processing: taken by an import, not settled yet;
 * - done: imported (or already imported); the row is the memory of what was taken while the
 *   file stays in the incoming directory;
 * - failed: refused; taken again once modified, put back in the incoming directory, or by
 *   the "retry-failed" action.
 */
#[ORM\Entity(repositoryClass: RemoteInboxFileRepository::class)]
#[ORM\UniqueConstraint(name: 'remote_inbox_file_path_uniq', columns: ['integration_id', 'path'])]
#[ORM\Index(columns: ['integration_id', 'status'], name: 'remote_inbox_file_status_idx')]
class RemoteInboxFile extends AbstractUuidEntity
{
    use CreatedAtTrait;
    use UpdatedAtTrait;

    final public const string STATUS_PENDING = 'pending';
    final public const string STATUS_PROCESSING = 'processing';
    final public const string STATUS_DONE = 'done';
    final public const string STATUS_FAILED = 'failed';

    #[ORM\ManyToOne(targetEntity: WorkspaceIntegration::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private ?WorkspaceIntegration $integration = null;

    /**
     * Path on the remote filesystem, from its root.
     */
    #[ORM\Column(type: Types::STRING, length: 1000, nullable: false)]
    private string $path;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $size = null;

    /**
     * Unix timestamp given by the remote filesystem.
     */
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $lastModified = null;

    #[ORM\Column(type: Types::STRING, length: 20, nullable: false)]
    private string $status = self::STATUS_PENDING;

    /**
     * A manifest (instructions of the files it lists), settled at the end of its import.
     */
    #[ORM\Column(type: Types::BOOLEAN, nullable: false, options: ['default' => false])]
    private bool $manifest = false;

    /**
     * The sidecar files (metadata, checksum), which follow the file.
     *
     * @var list<string>|null
     */
    #[ORM\Column(type: Types::JSON, nullable: true)]
    private ?array $sidecars = null;

    #[ORM\ManyToOne(targetEntity: AssetImport::class)]
    #[ORM\JoinColumn(nullable: true, onDelete: 'SET NULL')]
    private ?AssetImport $import = null;

    #[ORM\Column(type: Types::INTEGER, nullable: false, options: ['default' => 0])]
    private int $attempts = 0;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $error = null;

    /**
     * Where the file was moved out of the incoming directory after a failure (see "retry-failed").
     */
    #[ORM\Column(type: Types::STRING, length: 1000, nullable: true)]
    private ?string $movedTo = null;

    public function __construct(WorkspaceIntegration $integration, string $path)
    {
        parent::__construct();
        $this->integration = $integration;
        $this->path = $path;
    }

    public function getIntegration(): WorkspaceIntegration
    {
        return $this->integration;
    }

    public function getPath(): string
    {
        return $this->path;
    }

    public function getSize(): ?int
    {
        return $this->size;
    }

    public function getLastModified(): ?int
    {
        return $this->lastModified;
    }

    public function setObservation(?int $size, ?int $lastModified): void
    {
        $this->size = $size;
        $this->lastModified = $lastModified;
    }

    public function isSameObservation(?int $size, ?int $lastModified): bool
    {
        return $this->getSize() === $size && $this->getLastModified() === $lastModified;
    }

    public function getStatus(): string
    {
        return $this->status;
    }

    public function setStatus(string $status): void
    {
        $this->status = $status;
    }

    public function isManifest(): bool
    {
        return $this->manifest;
    }

    public function setManifest(bool $manifest): void
    {
        $this->manifest = $manifest;
    }

    /**
     * @return list<string>
     */
    public function getSidecars(): array
    {
        return $this->sidecars ?? [];
    }

    /**
     * @param list<string> $sidecars
     */
    public function setSidecars(array $sidecars): void
    {
        $this->sidecars = [] !== $sidecars ? $sidecars : null;
    }

    public function getImport(): ?AssetImport
    {
        return $this->import;
    }

    public function setImport(?AssetImport $import): void
    {
        $this->import = $import;
    }

    public function getAttempts(): int
    {
        return $this->attempts;
    }

    public function setAttempts(int $attempts): void
    {
        $this->attempts = $attempts;
    }

    public function getError(): ?string
    {
        return $this->error;
    }

    public function setError(?string $error): void
    {
        $this->error = $error;
    }

    public function getMovedTo(): ?string
    {
        return $this->movedTo;
    }

    public function setMovedTo(?string $movedTo): void
    {
        $this->movedTo = $movedTo;
    }
}
