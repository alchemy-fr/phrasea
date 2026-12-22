<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin;

use Alchemy\MessengerBundle\Transport\TestTransport;
use Alchemy\TestBundle\Helper\TestServicesTrait;
use Alchemy\Workflow\Message\JobConsumer;
use Alchemy\Workflow\Planner\WorkflowPlanner;
use Alchemy\Workflow\Repository\WorkflowRepositoryInterface;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\Repository\StateRepositoryInterface;
use Alchemy\Workflow\State\WorkflowState;
use Alchemy\WorkflowBundle\Entity\JobState as JobStateEntity;
use App\Consumer\Handler\Workflow\RetryRetryableJobs;
use App\Service\Workflow\Event\AssetIngestWorkflowEvent;
use App\Tests\Functional\DataboxTestTrait;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

class JobStateAdminTest extends AbstractDataboxAdminTestCase
{
    use DataboxTestTrait;
    use TestServicesTrait;

    private const string INDEX = '/admin/job-state';

    /**
     * @var InMemoryTransport[]
     */
    private array $queues = [];

    public function setUp(): void
    {
        parent::setUp();
        $this->client->loginUser($this->getAuthAdminUser(), 'admin');
        // The kernel must survive the redirect, otherwise the intercepting
        // transports are rebuilt and forget what was sent
        $this->client->disableReboot();

        foreach (['p2', 'heavy', 'heavy_low'] as $name) {
            /** @var TestTransport $transport */
            $transport = static::getContainer()->get('messenger.transport.'.$name);
            $this->queues[] = $transport->intercept();
        }
    }

    public function testRetryAllRetryableFailuresDispatchesTheRetry(): void
    {
        [$workflowId, $jobId] = $this->startIngest();
        $this->persistJobState($workflowId, $jobId, JobState::STATUS_FAILURE, true);

        $button = $this->loadPage(self::INDEX)->filter('form button[data-action-name="retryRetryableJobs"]');
        $this->assertCount(1, $button, 'the global action is on the list page');
        $form = $button->closest('form');
        $this->assertSame('POST', strtoupper((string) $form->attr('method')));

        $this->client->request('GET', $form->attr('action'));
        $this->assertCount(0, $this->getSentMessages(RetryRetryableJobs::class), 'a GET request retries nothing');

        $this->client->request('POST', $form->attr('action'));

        $this->assertResponseRedirects();
        $messages = $this->getSentMessages(RetryRetryableJobs::class);
        $this->assertCount(1, $messages);
        $this->assertNull($messages[0]->workspaceId);

        $crawler = $this->client->followRedirect();
        $this->assertStringContainsString('1 retryable failure(s) to be retried in the background', $crawler->filter('#flash-messages')->text());
    }

    public function testBatchRetryRetriesTheSelectedFailures(): void
    {
        [$workflowId, $jobId] = $this->startIngest();
        $failed = $this->persistJobState($workflowId, $jobId, JobState::STATUS_FAILURE, true);
        [$otherWorkflowId, $otherJobId] = $this->startIngest();
        $succeeded = $this->persistJobState($otherWorkflowId, $otherJobId, JobState::STATUS_SUCCESS, null);

        $button = $this->loadPage(self::INDEX)->filter('[data-action-name="batchRetryJobs"]');
        $this->assertCount(1, $button, 'the batch action is on the list page');
        $this->client->request('POST', $button->attr('data-action-url'), [
            'batchActionName' => 'batchRetryJobs',
            'entityFqcn' => JobStateEntity::class,
            'batchActionEntityIds' => [$failed->getId(), $succeeded->getId()],
            'batchActionCsrfToken' => $button->attr('data-action-csrf-token'),
        ]);

        $this->assertResponseRedirects();
        $messages = $this->getSentMessages(JobConsumer::class);
        $this->assertCount(1, $messages);
        $this->assertSame($workflowId, $messages[0]->getWorkflowId());

        $crawler = $this->client->followRedirect();
        $this->assertStringContainsString('1 job(s) retried, 1 skipped (not failed)', $crawler->filter('#flash-messages')->text());
    }

    /**
     * @return array{string, string} the workflow ID, and the ID of its first job
     */
    private function startIngest(): array
    {
        $workspace = $this->createWorkspace(['slug' => uniqid('job-states-')]);
        $asset = $this->createAsset(['workspace' => $workspace, 'ownerId' => 'custom_owner']);

        $container = static::getContainer();
        $event = AssetIngestWorkflowEvent::createEvent($asset);
        $state = new WorkflowState($container->get(StateRepositoryInterface::class), 'asset-ingest:'.$asset->getWorkspaceId(), $event);
        $container->get(StateRepositoryInterface::class)->persistWorkflowState($state);

        $workflow = $container->get(WorkflowRepositoryInterface::class)->loadWorkflowByName($state->getWorkflowName(), $event);
        $this->assertNotNull($workflow);
        $plan = new WorkflowPlanner([$workflow])->planEvent($event);

        return [$state->getId(), $plan->getStages()[0]->getRuns()[0]->getJob()->getId()];
    }

    private function persistJobState(string $workflowId, string $jobId, int $status, ?bool $retryable): JobState
    {
        $jobState = new JobState($workflowId, $jobId, $status);
        $jobState->setRetryable($retryable);
        static::getContainer()->get(StateRepositoryInterface::class)->persistJobState($jobState);

        return $jobState;
    }

    private function loadPage(string $path): Crawler
    {
        $crawler = $this->client->request('GET', $path);
        $this->assertSame(200, $this->client->getResponse()->getStatusCode(), 'On page: '.$path);

        return $crawler;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private function getSentMessages(string $class): array
    {
        $messages = [];
        foreach ($this->queues as $queue) {
            foreach ($queue->getSent() as $envelope) {
                if ($envelope->getMessage() instanceof $class) {
                    $messages[] = $envelope->getMessage();
                }
            }
        }

        return $messages;
    }
}
