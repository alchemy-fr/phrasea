<?php

declare(strict_types=1);

namespace App\Service\Workflow;

use Alchemy\Workflow\State\JobState as ModelJobState;
use Alchemy\Workflow\State\WorkflowState as ModelWorkflowState;
use Alchemy\WorkflowBundle\Entity\JobState;
use App\Consumer\Handler\Workflow\RetryRetryableJobs;
use App\Entity\Core\Workspace;
use App\Entity\Workflow\WorkflowState;
use App\Model\AuditLogActionEnum;
use App\Service\Log\AuditLogManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\QueryBuilder;
use Ramsey\Uuid\Doctrine\UuidType;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The jobs whose last attempt failed with a transient error (their automatic attempts are exhausted),
 * run again in the background: there may be tens of thousands of them.
 *
 * Queries the workflow states, never the assets.
 */
final readonly class RetryableJobsRetrier
{
    public const int BATCH_SIZE = 100;

    public function __construct(
        private EntityManagerInterface $em,
        private MessageBusInterface $bus,
        private AuditLogManager $auditLogManager,
    ) {
    }

    /**
     * @return int The number of jobs to run again
     */
    public function count(?string $workspaceId = null): int
    {
        return (int) $this->createQueryBuilder($workspaceId)
            ->select('COUNT(j.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * Queues the retry of the retryable jobs of a workspace, or of every workspace.
     *
     * @return int The number of jobs to run again
     */
    public function retry(?Workspace $workspace = null): int
    {
        $workspaceId = $workspace?->getId();
        $count = $this->count($workspaceId);

        $this->auditLogManager->log(AuditLogActionEnum::WorkflowRetryableJobsRetry, $workspace, [
            'count' => $count,
        ]);
        $this->em->flush();

        if ($count > 0) {
            $this->bus->dispatch(new RetryRetryableJobs($workspaceId));
        }

        return $count;
    }

    /**
     * @return string[] IDs of the workflows having retryable jobs, by ascending ID
     */
    public function findWorkflowIds(?string $workspaceId, ?string $after, int $limit): array
    {
        $qb = $this->createQueryBuilder($workspaceId)
            ->select('DISTINCT w.id')
            ->addOrderBy('w.id', 'ASC')
            ->setMaxResults($limit);

        if (null !== $after) {
            $qb
                ->andWhere('w.id > :after')
                ->setParameter('after', $after);
        }

        return array_map(strval(...), $qb->getQuery()->getSingleColumnResult());
    }

    private function createQueryBuilder(?string $workspaceId): QueryBuilder
    {
        $qb = $this->em->createQueryBuilder()
            ->from(JobState::class, 'j')
            ->innerJoin(WorkflowState::class, 'w', 'WITH', 'w.id = IDENTITY(j.workflow)')
            ->andWhere('j.status = :failure')
            ->andWhere('j.retryable = true')
            // Only the last state of the job: the earlier attempts were retried already
            ->andWhere(sprintf('NOT EXISTS (SELECT 1 FROM %s n WHERE n.workflow = j.workflow AND n.jobId = j.jobId AND n.number > j.number)', JobState::class))
            ->andWhere('w.status != :cancelled')
            ->setParameter('failure', ModelJobState::STATUS_FAILURE)
            ->setParameter('cancelled', ModelWorkflowState::STATUS_CANCELLED);

        if (null !== $workspaceId) {
            $qb
                ->andWhere('w.workspaceId = :workspaceId')
                ->setParameter('workspaceId', $workspaceId, UuidType::NAME);
        }

        return $qb;
    }
}
