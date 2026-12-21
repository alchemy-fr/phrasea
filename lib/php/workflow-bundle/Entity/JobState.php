<?php

declare(strict_types=1);

namespace Alchemy\WorkflowBundle\Entity;

use Alchemy\Workflow\State\JobState as ModelJobState;
use Alchemy\Workflow\State\StateUtil;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping as ORM;

/**
 * The "workflow" relation is mapped by EntityLoadListener, towards the configured workflow state entity.
 */
#[ORM\Entity]
#[ORM\Table(name: 'job_state')]
#[ORM\Index(name: 'workflow_job', columns: ['workflow_id', 'job_id'])]
#[ORM\Index(name: 'job_state_status_retryable', columns: ['status', 'retryable'])]
class JobState
{
    #[ORM\Column(type: Types::TEXT)]
    protected ?string $state = null;

    #[ORM\Column(type: Types::SMALLINT)]
    protected int $number;

    #[ORM\Column(type: Types::SMALLINT)]
    protected int $status;

    /**
     * Whether the error of a failed job is transient, so that the failures can be retried in bulk.
     */
    #[ORM\Column(type: Types::BOOLEAN, nullable: true)]
    protected ?bool $retryable = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE)]
    protected \DateTimeImmutable $triggeredAt;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    protected ?\DateTimeImmutable $startedAt = null;

    #[ORM\Column(type: Types::DATETIME_IMMUTABLE, nullable: true)]
    protected ?\DateTimeImmutable $endedAt = null;

    protected ?ModelJobState $jobState = null;

    public function __construct(
        #[ORM\Id]
        #[ORM\Column(type: Types::STRING, length: 36)]
        protected readonly string $id,
        protected ?WorkflowState $workflow,
        #[ORM\Column(type: Types::STRING, length: 100)]
        protected string $jobId,
    ) {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getState(): ?string
    {
        return $this->state;
    }

    public function getDuration(): ?float
    {
        return $this->getJobState()->getDuration();
    }

    public function getDurationString(): string
    {
        return StateUtil::getFormattedDuration($this->getDuration());
    }

    public function setState(ModelJobState $state, EntityManagerInterface $em): void
    {
        $this->state = serialize($state);
        $this->triggeredAt = $state->getTriggeredAt()->getDateTimeObject();
        $this->endedAt = $state->getEndedAt()?->getDateTimeObject();
        $this->startedAt = $state->getStartedAt()?->getDateTimeObject();
        $this->status = $state->getStatus();
        $this->number = $state->getNumber();
        $this->retryable = $state->isRetryable();
    }

    public function getJobState(): ModelJobState
    {
        if (null === $this->jobState) {
            $this->jobState = unserialize($this->getState());
            // Rows flagged in SQL, whose serialized state predates the flag
            if (null === $this->jobState->isRetryable() && null !== $this->retryable) {
                $this->jobState->setRetryable($this->retryable);
            }
        }

        return $this->jobState;
    }

    public function getOutputs(): array
    {
        return $this->getJobState()->getOutputs()->getArrayCopy();
    }

    public function getInputs(): array
    {
        return $this->getJobState()->getInputs()?->getArrayCopy() ?? [];
    }

    public function getErrors(): array
    {
        return $this->getJobState()->getErrors();
    }

    public function getSkipReason(): ?string
    {
        return $this->getJobState()->getSkipReason();
    }

    public function getWorkflow(): ?WorkflowState
    {
        return $this->workflow;
    }

    public function getStatus(): int
    {
        return $this->status;
    }

    public function getTriggeredAt(): \DateTimeImmutable
    {
        return $this->triggeredAt;
    }

    public function getStartedAt(): ?\DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function getEndedAt(): ?\DateTimeImmutable
    {
        return $this->endedAt;
    }

    public function getJobId(): string
    {
        return $this->jobId;
    }

    public function getNumber(): int
    {
        return $this->number;
    }

    public function isRetryable(): ?bool
    {
        return $this->retryable;
    }

    public function getAttempt(): int
    {
        return $this->getJobState()->getAttempt();
    }
}
