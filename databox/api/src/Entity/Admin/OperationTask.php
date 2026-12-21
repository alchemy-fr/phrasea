<?php

declare(strict_types=1);

namespace App\Entity\Admin;

use Alchemy\AuthBundle\Security\JwtUser;
use Alchemy\CoreBundle\Entity\AbstractUuidEntity;
use Alchemy\CoreBundle\Entity\Traits\CreatedAtTrait;
use ApiPlatform\Metadata\ApiProperty;
use ApiPlatform\Metadata\ApiResource;
use ApiPlatform\Metadata\Delete;
use ApiPlatform\Metadata\Get;
use ApiPlatform\Metadata\GetCollection;
use ApiPlatform\Metadata\Link;
use ApiPlatform\Metadata\Post;
use App\Api\Model\Input\OperationTaskInput;
use App\Api\Model\Output\UserOutput;
use App\Api\Processor\CancelOperationTaskProcessor;
use App\Api\Processor\DeleteOperationTaskProcessor;
use App\Api\Processor\RunOperationTaskProcessor;
use App\Entity\Traits\OwnerIdTrait;
use App\Util\Time;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\Mapping as ORM;
use Ramsey\Uuid\Doctrine\UuidType;
use Ramsey\Uuid\UuidInterface;

#[ApiResource(
    shortName: 'operation-task',
    operations: [
        new GetCollection(),
        new Get(),
        new Post(
            input: OperationTaskInput::class,
            processor: RunOperationTaskProcessor::class
        ),
        new Post(
            uriTemplate: '/operation-tasks/{id}/cancel',
            throwOnNotFound: true,
            uriVariables: [
                'id' => new Link(fromClass: self::class, identifiers: ['id']),
            ],
            status: 200,
            input: false,
            processor: CancelOperationTaskProcessor::class,
            name: 'cancel_operation_task',
        ),
        new Delete(processor: DeleteOperationTaskProcessor::class),
    ],
    order: ['createdAt' => 'DESC'],
    security: 'is_granted("'.JwtUser::ROLE_ADMIN.'")',
)]
#[ORM\Table]
#[ORM\Entity]
#[ORM\Index(columns: ['task'], name: 'operation_task_idx')]
#[ORM\Index(columns: ['status'], name: 'operation_status_idx')]
class OperationTask extends AbstractUuidEntity
{
    use CreatedAtTrait;
    use OwnerIdTrait;

    final public const int STATUS_PENDING = 0;
    final public const int STATUS_IN_PROGRESS = 1;
    final public const int STATUS_COMPLETED = 2;
    final public const int STATUS_FAILED = 3;
    final public const int STATUS_CANCELLED = 4;

    public const array STATUS_CHOICES = [
        'Pending' => self::STATUS_PENDING,
        'In Progress' => self::STATUS_IN_PROGRESS,
        'Completed' => self::STATUS_COMPLETED,
        'Failed' => self::STATUS_FAILED,
        'Cancelled' => self::STATUS_CANCELLED,
    ];

    #[ORM\Column(type: Types::STRING, length: 255, nullable: false)]
    private ?string $task = null;

    /**
     * @var array<string, mixed>
     */
    #[ORM\Column(type: Types::JSON, nullable: false)]
    private array $payload = [];

    #[ORM\Column(type: Types::SMALLINT, nullable: false)]
    private ?int $status = self::STATUS_PENDING;

    #[ORM\Column(type: Types::TEXT, nullable: true)]
    private ?string $output = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $startedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    private ?\DateTimeImmutable $endedAt = null;

    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $progress = null;

    // Number of item to process
    #[ORM\Column(type: Types::BIGINT, nullable: true)]
    private ?int $itemTotal = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $estimated = null;

    #[ORM\Column(type: Types::STRING, length: 255, nullable: true)]
    private ?string $remaining = null;

    /**
     * Last asset claimed by a task that walks the assets of a workspace in id order
     * (see OperationTaskItem). Only written by atomic DQL updates.
     */
    #[ORM\Column(name: 'item_cursor', type: UuidType::NAME, nullable: true)]
    private UuidInterface|string|null $itemCursor = null; // @phpstan-ignore property.unusedType, property.unusedType (hydrated by Doctrine, written by DQL updates only)

    public ?UserOutput $owner = null;

    /**
     * Workflows started by a workspace ingestion, by status (started, success, failure,
     * cancelled): set by OperationTaskNormalizer on the item operations only.
     *
     * @var array<string, int>|null
     */
    #[ApiProperty(writable: false)]
    public ?array $workflowCounts = null;

    public function getTask(): ?string
    {
        return $this->task;
    }

    public function setTask(?string $task): void
    {
        $this->task = $task;
    }

    /**
     * @return array<string, mixed>
     */
    public function getPayload(): array
    {
        return $this->payload;
    }

    /**
     * @param array<string, mixed> $payload
     */
    public function setPayload(array $payload): void
    {
        $this->payload = $payload;
    }

    public function getTimeTaken(): ?int
    {
        if (null === $this->startedAt) {
            return null;
        }

        if (null === $this->endedAt) {
            return new \DateTimeImmutable()->getTimestamp() - $this->startedAt->getTimestamp();
        }

        return $this->endedAt->getTimestamp() - $this->startedAt->getTimestamp();
    }

    public function getTimeTakenUnit(): ?string
    {
        $took = $this->getTimeTaken();

        if (null === $took) {
            return null;
        }

        return Time::time2string($took);
    }

    public function getEstimated(): ?string
    {
        return $this->estimated;
    }

    public function setEstimated(?string $estimated): void
    {
        $this->estimated = $estimated;
    }

    public function getRemaining(): ?string
    {
        return $this->remaining;
    }

    public function setRemaining(?string $remaining): void
    {
        $this->remaining = $remaining;
    }

    public function getStatus(): ?int
    {
        return $this->status;
    }

    public function setStatus(?int $status): void
    {
        $this->status = $status;
    }

    /**
     * Whether the task can still be cancelled: it has not run yet or is running.
     */
    #[ApiProperty(readable: false, writable: false)]
    public function isCancellable(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_IN_PROGRESS], true);
    }

    /**
     * Whether the task has reached a final state (successful or not) and can be deleted.
     */
    #[ApiProperty(readable: false, writable: false)]
    public function isTerminated(): bool
    {
        return in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_FAILED, self::STATUS_CANCELLED], true);
    }

    public function getStartedAt(): ?\DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function setStartedAt(?\DateTimeImmutable $startedAt): void
    {
        $this->startedAt = $startedAt;
    }

    public function getEndedAt(): ?\DateTimeImmutable
    {
        return $this->endedAt;
    }

    public function setEndedAt(?\DateTimeImmutable $endedAt): void
    {
        $this->endedAt = $endedAt;
    }

    public function getProgressString(): ?string
    {
        if (null !== $this->progress && $this->itemTotal > 0) {
            return sprintf('%d/%d (%d%%)', $this->progress, $this->itemTotal, round($this->progress / $this->itemTotal * 100));
        }

        return null;
    }

    public function getProgress(): ?int
    {
        return $this->progress;
    }

    public function setProgress(?int $progress): void
    {
        $this->progress = $progress;
    }

    #[ApiProperty(
        description: 'Progression of the task in percentage',
        readable: true,
        writable: false,
    )]
    public function getProgression(): ?int
    {
        $progress = $this->getProgress();

        $itemTotal = $this->getItemTotal();

        if (null === $progress || null === $itemTotal || $itemTotal <= 0) {
            return null;
        }

        return (int) round($progress / $itemTotal * 100);
    }

    public function getItemTotal(): ?int
    {
        return $this->itemTotal;
    }

    public function setItemTotal(?int $itemTotal): void
    {
        $this->itemTotal = $itemTotal;
    }

    #[ApiProperty(readable: false, writable: false)]
    public function getItemCursor(): ?string
    {
        return null !== $this->itemCursor ? (string) $this->itemCursor : null;
    }

    public function getOutput(): ?string
    {
        return $this->output;
    }

    public function appendOutput(string $output): void
    {
        $this->output ??= '';
        $this->output .= $output;
    }
}
