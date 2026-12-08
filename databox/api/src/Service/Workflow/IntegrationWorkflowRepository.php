<?php

declare(strict_types=1);

namespace App\Service\Workflow;

use Alchemy\Workflow\Event\WorkflowEvent;
use Alchemy\Workflow\Model\Job;
use Alchemy\Workflow\Model\JobList;
use Alchemy\Workflow\Model\Workflow;
use Alchemy\Workflow\Normalizer\DisabledNeedNormalizer;
use Alchemy\Workflow\Repository\WorkflowRepositoryInterface;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\FilterNeedIntegrationInterface;
use App\Integration\IntegrationManager;
use App\Integration\WorkflowIntegrationInterface;
use App\Notification\ExceptionNotifier;
use App\Notification\UserNotifyableException;
use App\Service\Workflow\Action\ImportSourceFileAction;
use App\Service\Workflow\Event\AssetIngestWorkflowEvent;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;

final readonly class IntegrationWorkflowRepository implements WorkflowRepositoryInterface
{
    private const string ASSET_INGEST_NAME = 'asset-ingest';
    private const string ATTRIBUTES_UPDATE_NAME = 'attributes-update';
    private const array ROOT_WORKFLOWS = [
        self::ATTRIBUTES_UPDATE_NAME,
        self::ASSET_INGEST_NAME,
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private IntegrationManager $integrationManager,
        private WorkflowRepositoryInterface $decorated,
        private ExceptionNotifier $exceptionNotifier,
        private LoggerInterface $logger,
    ) {
    }

    public function loadWorkflowByName(string $name, ?WorkflowEvent $event = null): ?Workflow
    {
        foreach (self::ROOT_WORKFLOWS as $rootName) {
            $prefix = $rootName.':';
            if (str_starts_with($name, $prefix)) {
                $workspaceId = substr($name, strlen($prefix));

                $workflow = $this->decorated->loadWorkflowByName($rootName, $event);

                return $this->createIntegrationsToWorkflow($workflow, $workspaceId, $event);
            }
        }

        return $this->decorated->loadWorkflowByName($name, $event);
    }

    public function getWorkflowsByEvent(WorkflowEvent $event): array
    {
        $inputs = $event->getInputs();
        $workspaceId = $inputs['workspaceId'] ?? null;

        $workflows = $this->decorated->getWorkflowsByEvent($event);
        if (empty($workspaceId)) {
            return $workflows;
        }

        foreach ($workflows as $key => $workflow) {
            $workflows[$key] = $this->createIntegrationsToWorkflow($workflow, $workspaceId, $event);
        }

        return $workflows;
    }

    private function createIntegrationsToWorkflow(Workflow $workflow, string $workspaceId, ?WorkflowEvent $event): Workflow
    {
        if (!in_array($workflow->getName(), self::ROOT_WORKFLOWS, true)) {
            return $workflow;
        }

        $integrationWorkflow = clone $workflow;
        $integrationWorkflow->rename($workflow->getName().':'.$workspaceId);
        $jobList = $integrationWorkflow->getJobs();

        // Decided from the event, never from the current source: the definition is
        // reloaded at each step of the run, after the import is done.
        if (self::ASSET_INGEST_NAME === $workflow->getName() && !AssetIngestWorkflowEvent::isImportSourceRequired($event)) {
            self::removeJob($jobList, ImportSourceFileAction::JOB_ID);
        }

        $hardWrittenJobsId = $integrationWorkflow->getJobIds();

        $workspaceIntegrations = $this->em->getRepository(WorkspaceIntegration::class)
            ->findBy([
                'workspace' => $workspaceId,
            ], [
                'createdAt' => 'ASC',
                'id' => 'ASC',
            ]);

        /* @var Job $jobMap */
        $jobMap = [];
        $integrationConfigs = [];
        foreach ($workspaceIntegrations as $workspaceIntegration) {
            $config = $this->integrationManager->getIntegrationConfiguration($workspaceIntegration);

            if ($config->getIntegration() instanceof WorkflowIntegrationInterface) {
                $integrationConfigs[$workspaceIntegration->getId()] = $config;
            }
        }

        foreach ($integrationConfigs as $config) {
            $jobs = [];
            $integration = $config->getIntegration();

            assert($integration instanceof WorkflowIntegrationInterface);

            /** @var Job $jobDefinition */
            foreach ($integration->getWorkflowJobDefinitions($config, $workflow) as $jobDefinition) {
                $jobList->offsetSet($jobDefinition->getId(), $jobDefinition);
                $jobDefinition->setContinueOnError(true);

                if (!$config->getWorkspaceIntegration()->isEnabled()) {
                    $jobDefinition->markDisabled('Integration is disabled');
                }

                $jobs[] = $jobDefinition;
            }
            $jobMap[$config->getIntegrationId()] = $jobs;
        }

        foreach ($integrationConfigs as $config) {
            $workspaceIntegration = $config->getWorkspaceIntegration();
            $integration = $config->getIntegration();

            foreach ($workspaceIntegration->getNeeds() as $need) {
                $neededConfig = $integrationConfigs[$need->getId()] ?? null;
                foreach ($jobMap[$workspaceIntegration->getId()] as $job) {
                    $needList = $job->getNeeds();

                    $neededJobs = null;
                    if ($integration instanceof FilterNeedIntegrationInterface && null !== $neededConfig) {
                        try {
                            $neededJobs = $integration->getNeededJobs($config, $neededConfig, $job);
                        } catch (UserNotifyableException $e) {
                            $this->exceptionNotifier->notifyException($e);
                        } catch (\Exception $e) {
                            $this->logger->alert(
                                sprintf('Error while getting needed jobs for integration "%s"', $workspaceIntegration->getWorkspaceId()),
                                ['exception' => $e]
                            );
                        }
                    }

                    foreach ($jobMap[$workspaceIntegration->getId()] as $j) {
                        if ($needList->has($j->getId())) {
                            continue 2;
                        }
                    }

                    foreach ($jobMap[$need->getId()] as $neededJob) {
                        if (null === $neededJobs || in_array($neededJob->getId(), $neededJobs, true)) {
                            $needList->append($neededJob->getId());
                        }
                    }
                }
            }
        }

        // Prepend hard written dependencies to all jobs
        if (!empty($hardWrittenJobsId)) {
            foreach ($integrationWorkflow->getJobs() as $job) {
                $needList = $job->getNeeds();
                if (0 === $needList->count() && !in_array($job->getId(), $hardWrittenJobsId, true)) {
                    foreach ($hardWrittenJobsId as $hardWrittenJobId) {
                        $needList->append($hardWrittenJobId);
                    }
                }
            }
        }

        new DisabledNeedNormalizer()->normalizeWorkflow($integrationWorkflow);

        return $integrationWorkflow;
    }

    /**
     * Jobs are shared with the definition the list was cloned from:
     * a job whose needs change is replaced by a clone.
     */
    private static function removeJob(JobList $jobList, string $jobId): void
    {
        if (!$jobList->offsetExists($jobId)) {
            return;
        }

        $jobList->offsetUnset($jobId);

        /** @var Job $job */
        foreach ($jobList->getArrayCopy() as $id => $job) {
            if (!$job->getNeeds()->has($jobId)) {
                continue;
            }

            $job = clone $job;
            $needs = $job->getNeeds();
            $needs->exchangeArray(array_values(array_filter(
                $needs->getArrayCopy(),
                static fn (string $need): bool => $need !== $jobId,
            )));
            $jobList->offsetSet($id, $job);
        }
    }

    public function loadAll(): void
    {
    }
}
