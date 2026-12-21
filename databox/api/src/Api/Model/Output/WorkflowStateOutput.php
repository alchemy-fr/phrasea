<?php

declare(strict_types=1);

namespace App\Api\Model\Output;

use ApiPlatform\Metadata\ApiProperty;
use App\Entity\Workflow\WorkflowState;
use Symfony\Component\Serializer\Attribute\Groups;

class WorkflowStateOutput
{
    #[Groups(['_'])]
    #[ApiProperty(identifier: true)]
    public string $id;

    #[Groups([WorkflowState::GROUP_LIST])]
    public string $name;

    #[Groups([WorkflowState::GROUP_LIST])]
    public int $status;

    /**
     * Rank of the run among the runs of the same workflow on its asset.
     */
    #[Groups([WorkflowState::GROUP_LIST])]
    public ?int $number = null;

    #[Groups([WorkflowState::GROUP_LIST])]
    public ?string $eventName = null;

    #[Groups([WorkflowState::GROUP_LIST])]
    public \DateTimeImmutable $startedAt;

    #[Groups([WorkflowState::GROUP_LIST])]
    public ?\DateTimeImmutable $endedAt = null;

    #[Groups([WorkflowState::GROUP_LIST])]
    public ?string $duration = null;

    #[Groups([WorkflowState::GROUP_LIST])]
    public ?string $assetId = null;

    #[Groups([WorkflowState::GROUP_LIST])]
    public ?string $assetName = null;

    /**
     * The workflow name before its first ":", e.g. "asset-ingest".
     */
    #[Groups([WorkflowState::GROUP_LIST])]
    public ?string $type = null;

    #[Groups([WorkflowState::GROUP_LIST])]
    public ?string $workspaceId = null;

    /**
     * The operation task that started the workflow.
     */
    #[Groups([WorkflowState::GROUP_LIST])]
    public ?string $operationTaskId = null;

    /**
     * Only for a running workflow, when its definition could be loaded.
     */
    #[Groups([WorkflowState::GROUP_LIST])]
    public ?WorkflowProgressOutput $progress = null;
}
