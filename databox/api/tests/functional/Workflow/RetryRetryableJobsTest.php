<?php

declare(strict_types=1);

namespace App\Tests\Functional\Workflow;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\Workflow\Message\JobConsumer;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\Repository\StateRepositoryInterface;
use Alchemy\Workflow\State\WorkflowState as ModelWorkflowState;
use App\Consumer\Handler\Workflow\RetryRetryableJobs;
use App\Consumer\Handler\Workflow\RetryRetryableJobsHandler;
use App\Entity\Core\Workspace;
use App\Entity\Log\AuditLog;
use App\Model\AuditLogActionEnum;
use App\Service\Workflow\Event\AssetIngestWorkflowEvent;
use App\Service\Workflow\RetryableJobsRetrier;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\InterceptedTransports;
use PHPUnit\Framework\Attributes\DataProvider;

final class RetryRetryableJobsTest extends AbstractDataboxTestCase
{
    private const string OWNER = KeycloakClientTestMock::USER_UID;
    private const string OTHER = KeycloakClientTestMock::OTHER_USER_UID;

    public function testTheRetryableFailuresOfTheWorkspaceAreRetried(): void
    {
        $workspace = $this->createWorkspace(['ownerId' => self::OWNER, 'slug' => 'retry-1']);
        $retryable = $this->startIngest($workspace);
        $jobId = $this->getFirstJobId($retryable);
        $this->persistJobState($retryable, $jobId, JobState::STATUS_FAILURE, 0, true);

        // Not retried: a final failure, a failure retried already, a cancelled run, another workspace
        $final = $this->startIngest($workspace);
        $this->persistJobState($final, $jobId, JobState::STATUS_FAILURE, 0, false);
        $retried = $this->startIngest($workspace);
        $this->persistJobState($retried, $jobId, JobState::STATUS_FAILURE, 0, true);
        $this->persistJobState($retried, $jobId, JobState::STATUS_SUCCESS, 1, null);
        $cancelled = $this->startIngest($workspace);
        $this->persistJobState($cancelled, $jobId, JobState::STATUS_FAILURE, 0, true);
        $cancelled->setStatus(ModelWorkflowState::STATUS_CANCELLED);
        $this->getStateRepository()->persistWorkflowState($cancelled);
        $otherWorkspace = $this->startIngest($this->createWorkspace(['ownerId' => self::OWNER, 'slug' => 'retry-2']));
        $this->persistJobState($otherWorkspace, $jobId, JobState::STATUS_FAILURE, 0, true);

        $client = static::createClient();
        $queue = InterceptedTransports::intercept(static::getContainer(), 'p2', 'heavy', 'heavy_low');

        $response = $client->request('POST', '/workspaces/'.$workspace->getId().'/workflows/retry-retryable-jobs', [
            'headers' => $this->headers(self::OWNER),
        ]);

        $this->assertResponseStatusCodeSame(202);
        $this->assertSame(['count' => 1], $response->toArray());

        $messages = $this->getSentMessages($queue, RetryRetryableJobs::class);
        $this->assertCount(1, $messages);
        $this->assertSame($workspace->getId(), $messages[0]->workspaceId);
        $queue->reset();

        self::getEntityManager()->clear();
        self::getContainer()->get(RetryRetryableJobsHandler::class)($messages[0]);

        $jobMessages = $this->getSentMessages($queue, JobConsumer::class);
        $this->assertCount(1, $jobMessages);
        $this->assertSame($retryable->getId(), $jobMessages[0]->getWorkflowId());

        self::getEntityManager()->clear();
        $stateRepository = $this->getStateRepository();
        $last = $stateRepository->getLastJobState($retryable->getId(), $jobId);
        $this->assertSame(JobState::STATUS_TRIGGERED, $last->getStatus());
        $this->assertSame(1, $last->getAttempt());
        $this->assertTrue($last->getInputs()['rerun']);
        foreach ([[$final, 1], [$retried, 2], [$cancelled, 1], [$otherWorkspace, 1]] as [$state, $expectedCount]) {
            $this->assertCount($expectedCount, $stateRepository->getJobStates($state->getId(), $jobId));
        }

        $this->assertSame(0, self::getContainer()->get(RetryableJobsRetrier::class)->count($workspace->getId()));
        $log = self::getEntityManager()->getRepository(AuditLog::class)->findOneBy(['action' => AuditLogActionEnum::WorkflowRetryableJobsRetry]);
        $this->assertInstanceOf(AuditLog::class, $log);
        $this->assertSame(['count' => 1], $log->getData());
    }

    public function testNothingToRetryDispatchesNothing(): void
    {
        $workspace = $this->createWorkspace(['ownerId' => self::OWNER, 'slug' => 'retry-3']);

        $client = static::createClient();
        $queue = InterceptedTransports::intercept(static::getContainer(), 'p2');

        $response = $client->request('POST', '/workspaces/'.$workspace->getId().'/workflows/retry-retryable-jobs', [
            'headers' => $this->headers(self::OWNER),
        ]);

        $this->assertResponseStatusCodeSame(202);
        $this->assertSame(['count' => 0], $response->toArray());
        $this->assertSame([], $this->getSentMessages($queue, RetryRetryableJobs::class));
    }

    /**
     * @return iterable<string, array{string|null, int}>
     */
    public static function getUnauthorizedCallers(): iterable
    {
        yield 'anonymous' => [null, 401];
        yield 'user who cannot edit the workspace' => [self::OTHER, 403];
    }

    #[DataProvider('getUnauthorizedCallers')]
    public function testOnlyTheWorkspaceEditorsCanRetry(?string $userId, int $expectedCode): void
    {
        $workspace = $this->createWorkspace(['ownerId' => self::OWNER, 'slug' => 'retry-4']);
        $this->addUserOnWorkspace(self::OTHER, $workspace->getId());

        static::createClient()->request('POST', '/workspaces/'.$workspace->getId().'/workflows/retry-retryable-jobs', [
            'headers' => $this->headers($userId),
        ]);

        $this->assertResponseStatusCodeSame($expectedCode);
    }

    public function testUnknownWorkspaceIs404(): void
    {
        static::createClient()->request('POST', '/workspaces/00000000-0000-4000-8000-000000000000/workflows/retry-retryable-jobs', [
            'headers' => $this->headers(KeycloakClientTestMock::ADMIN_UID),
        ]);

        $this->assertResponseStatusCodeSame(404);
    }

    public function testEveryWorkspaceIsRetriedWithoutWorkspace(): void
    {
        $first = $this->startIngest($this->createWorkspace(['ownerId' => self::OWNER, 'slug' => 'retry-5']));
        $jobId = $this->getFirstJobId($first);
        $this->persistJobState($first, $jobId, JobState::STATUS_FAILURE, 0, true);
        $second = $this->startIngest($this->createWorkspace(['ownerId' => self::OWNER, 'slug' => 'retry-6']));
        $this->persistJobState($second, $jobId, JobState::STATUS_FAILURE, 0, true);

        $this->assertSame(2, self::getContainer()->get(RetryableJobsRetrier::class)->count());
    }

    /**
     * @return array<string, string>
     */
    private function headers(?string $userId): array
    {
        return null === $userId ? [] : [
            'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor($userId),
        ];
    }

    private function getStateRepository(): StateRepositoryInterface
    {
        return self::getContainer()->get(StateRepositoryInterface::class);
    }

    private function startIngest(Workspace $workspace): ModelWorkflowState
    {
        $asset = $this->createAsset([
            'workspace' => $workspace,
            'ownerId' => self::OWNER,
        ]);

        $stateRepository = $this->getStateRepository();
        $state = new ModelWorkflowState(
            $stateRepository,
            'asset-ingest:'.$asset->getWorkspaceId(),
            AssetIngestWorkflowEvent::createEvent($asset),
        );
        $stateRepository->persistWorkflowState($state);

        return $state;
    }

    private function getFirstJobId(ModelWorkflowState $state): string
    {
        $response = static::createClient()->request('GET', '/workflows/'.$state->getId(), [
            'headers' => $this->headers(self::OWNER),
        ]);
        $this->assertResponseIsSuccessful();

        return $response->toArray()['stages'][0]['jobs'][0]['jobId'];
    }

    private function persistJobState(ModelWorkflowState $workflow, string $jobId, int $status, int $number, ?bool $retryable): void
    {
        $jobState = new JobState($workflow->getId(), $jobId, $status, null, $number);
        $jobState->setRetryable($retryable);
        $this->getStateRepository()->persistJobState($jobState);
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return list<T>
     */
    private function getSentMessages(InterceptedTransports $queue, string $class): array
    {
        return array_values(array_filter(
            array_map(static fn ($envelope): object => $envelope->getMessage(), $queue->getSent()),
            static fn (object $message): bool => $message instanceof $class,
        ));
    }
}
