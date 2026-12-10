<?php

declare(strict_types=1);

namespace Alchemy\Workflow\Repository;

use Alchemy\Workflow\Event\WorkflowEvent;
use Alchemy\Workflow\Model\Workflow;

interface WorkflowRepositoryInterface
{
    /**
     * @param WorkflowEvent|null $event the event of the run the definition is loaded for, if any
     */
    public function loadWorkflowByName(string $name, ?WorkflowEvent $event = null): ?Workflow;

    /**
     * @return Workflow[]
     */
    public function getWorkflowsByEvent(WorkflowEvent $event): array;

    public function loadAll(): void;
}
