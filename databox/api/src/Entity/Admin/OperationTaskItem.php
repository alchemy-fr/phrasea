<?php

declare(strict_types=1);

namespace App\Entity\Admin;

use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\Uuid;
use Ramsey\Uuid\UuidInterface;

/**
 * An asset taken by a task that processes the assets of a workspace a few at a time
 * (ingest_workspace_assets): claimed when its processing starts, done when it ends.
 *
 * The asset is referenced by its id only, without foreign key: deleting the asset
 * must not erase the row, which keeps the task progress exact.
 */
#[ORM\Table]
#[ORM\Entity]
#[ORM\UniqueConstraint(name: 'operation_task_item_asset_uniq', columns: ['task_id', 'asset_id'])]
#[ORM\Index(columns: ['task_id', 'done_at'], name: 'operation_task_item_done_idx')]
class OperationTaskItem extends AbstractUuidEntity
{
    #[ORM\ManyToOne(targetEntity: OperationTask::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private OperationTask $task;

    #[ORM\Column(type: UuidType::NAME, nullable: false)]
    private UuidInterface $assetId;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: false)]
    private \DateTimeImmutable $claimedAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $doneAt = null; // @phpstan-ignore property.unusedType (hydrated by Doctrine, written by DQL updates only)

    public function __construct(OperationTask $task, string $assetId, \DateTimeImmutable $claimedAt)
    {
        parent::__construct();
        $this->task = $task;
        $this->assetId = Uuid::fromString($assetId);
        $this->claimedAt = $claimedAt;
    }

    public function getTask(): OperationTask
    {
        return $this->task;
    }

    public function getTaskId(): string
    {
        return $this->task->getId();
    }

    public function getAssetId(): string
    {
        return (string) $this->assetId;
    }

    public function getClaimedAt(): \DateTimeImmutable
    {
        return $this->claimedAt;
    }

    public function getDoneAt(): ?\DateTimeImmutable
    {
        return $this->doneAt;
    }
}
