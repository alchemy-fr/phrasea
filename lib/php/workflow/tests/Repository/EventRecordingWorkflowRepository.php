<?php

declare(strict_types=1);

namespace Alchemy\Workflow\Tests\Repository;

use Alchemy\Workflow\Event\WorkflowEvent;
use Alchemy\Workflow\Model\Workflow;
use Alchemy\Workflow\Repository\WorkflowRepositoryInterface;

final class EventRecordingWorkflowRepository implements WorkflowRepositoryInterface
{
    /**
     * @var array<int, array{string, WorkflowEvent|null}> the name and event of each loadWorkflowByName() call
     */
    public array $loads = [];

    public function __construct(private readonly WorkflowRepositoryInterface $decorated)
    {
    }

    public function loadWorkflowByName(string $name, ?WorkflowEvent $event = null): ?Workflow
    {
        $this->loads[] = [$name, $event];

        return $this->decorated->loadWorkflowByName($name, $event);
    }

    public function getWorkflowsByEvent(WorkflowEvent $event): array
    {
        return $this->decorated->getWorkflowsByEvent($event);
    }

    public function loadAll(): void
    {
        $this->decorated->loadAll();
    }
}
