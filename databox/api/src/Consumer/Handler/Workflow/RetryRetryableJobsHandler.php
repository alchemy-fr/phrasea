<?php

declare(strict_types=1);

namespace App\Consumer\Handler\Workflow;

use Alchemy\Workflow\Exception\WorkflowStateNotFoundException;
use Alchemy\Workflow\WorkflowOrchestrator;
use Alchemy\WorkflowBundle\Doctrine\DoctrineStateRepository;
use App\Service\Workflow\RetryableJobsRetrier;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class RetryRetryableJobsHandler
{
    public function __construct(
        private RetryableJobsRetrier $retrier,
        private WorkflowOrchestrator $workflowOrchestrator,
        private EntityManagerInterface $em,
        #[Autowire(service: 'alchemy.workflow.state_repository')]
        private DoctrineStateRepository $stateRepository,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(RetryRetryableJobs $message): void
    {
        $after = null;
        $jobCount = 0;
        do {
            $workflowIds = $this->retrier->findWorkflowIds($message->workspaceId, $after, RetryableJobsRetrier::BATCH_SIZE);
            foreach ($workflowIds as $workflowId) {
                $after = $workflowId;
                try {
                    $jobCount += $this->workflowOrchestrator->retryRetryableJobs($workflowId);
                } catch (WorkflowStateNotFoundException) {
                    // Removed along with its asset meanwhile
                } catch (\Throwable $e) {
                    $this->logger->error(sprintf('Could not retry the retryable jobs of workflow "%s": %s', $workflowId, $e->getMessage()), [
                        'exception' => $e,
                    ]);
                }
            }

            // The state repository keeps the entities it loaded: both go together
            $this->stateRepository->flush();
            $this->em->clear();
        } while (count($workflowIds) >= RetryableJobsRetrier::BATCH_SIZE);

        $this->logger->info(sprintf('%d retryable job(s) retried%s', $jobCount, null !== $message->workspaceId ? sprintf(' in workspace "%s"', $message->workspaceId) : ''));
    }
}
