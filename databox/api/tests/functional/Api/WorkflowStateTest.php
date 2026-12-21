<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\Workflow\Event\WorkflowEvent;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\Repository\StateRepositoryInterface;
use Alchemy\Workflow\State\WorkflowState as ModelWorkflowState;
use ApiPlatform\Test\Client;
use App\Entity\Core\Asset;
use App\Service\Asset\WorkspaceAssetIngester;
use App\Service\Workflow\Event\AssetIngestWorkflowEvent;
use App\Service\Workflow\Event\AttributeUpdateWorkflowEvent;
use App\Service\Workflow\Event\IncomingUploaderFileWorkflowEvent;
use App\Tests\Functional\AbstractDataboxTestCase;
use Doctrine\Bundle\DoctrineBundle\DataCollector\DoctrineDataCollector;
use PHPUnit\Framework\Attributes\DataProvider;

class WorkflowStateTest extends AbstractDataboxTestCase
{
    /**
     * @return array<string, string>
     */
    private function headers(string $userId): array
    {
        return [
            'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor($userId),
        ];
    }

    private function startWorkflow(Asset $asset, string $rootName): string
    {
        /** @var StateRepositoryInterface $stateRepository */
        $stateRepository = self::getContainer()->get(StateRepositoryInterface::class);
        $event = 'asset-ingest' === $rootName
            ? AssetIngestWorkflowEvent::createEvent($asset)
            : AttributeUpdateWorkflowEvent::createEvent([], $asset->getId(), $asset->getWorkspaceId());

        $state = new ModelWorkflowState(
            $stateRepository,
            $rootName.':'.$asset->getWorkspaceId(),
            $event,
        );
        $stateRepository->persistWorkflowState($state);

        return $state->getId();
    }

    public function testRunsAreNumberedAndListedToWhoCanEditTheAsset(): void
    {
        $asset = $this->createAsset(['ownerId' => KeycloakClientTestMock::USER_UID]);
        $otherAsset = $this->createAsset();
        $this->addUserOnWorkspace(KeycloakClientTestMock::USER_UID, $asset->getWorkspaceId());

        $ingest1 = $this->startWorkflow($asset, 'asset-ingest');
        $update1 = $this->startWorkflow($asset, 'attributes-update');
        $ingest2 = $this->startWorkflow($asset, 'asset-ingest');
        $otherIngest1 = $this->startWorkflow($otherAsset, 'asset-ingest');

        $client = static::createClient();

        // Admins list every run (the runs above started within the same second:
        // their order is not checked)
        $response = $client->request('GET', '/workflows', [
            'headers' => $this->headers(KeycloakClientTestMock::ADMIN_UID),
        ]);
        $this->assertResponseIsSuccessful();
        $numbers = [];
        foreach ($response->toArray()['member'] as $item) {
            $numbers[$item['id']] = $item['number'];
        }
        $expected = [
            $otherIngest1 => 1,
            $ingest2 => 2,
            $update1 => 1,
            $ingest1 => 1,
        ];
        ksort($expected);
        ksort($numbers);
        $this->assertSame($expected, $numbers);

        // The others must filter on an asset they can edit
        $response = $client->request('GET', '/workflows', [
            'headers' => $this->headers(KeycloakClientTestMock::USER_UID),
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $response->toArray()['member']);

        $response = $client->request('GET', '/workflows', [
            'query' => ['asset' => '/assets/'.$otherAsset->getId()],
            'headers' => $this->headers(KeycloakClientTestMock::USER_UID),
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $response->toArray()['member']);

        $response = $client->request('GET', '/workflows', [
            'query' => ['asset' => '/assets/'.$asset->getId()],
            'headers' => $this->headers(KeycloakClientTestMock::USER_UID),
        ]);
        $this->assertResponseIsSuccessful();
        $items = $response->toArray()['member'];
        $this->assertEqualsCanonicalizing([$ingest2, $update1, $ingest1], array_column($items, 'id'));
        $item = $items[array_search($ingest2, array_column($items, 'id'), true)];
        $this->assertSame('asset-ingest:'.$asset->getWorkspaceId(), $item['name']);
        $this->assertSame($asset->getId(), $item['assetId']);
        $this->assertSame('asset_ingest', $item['eventName']);
        $this->assertArrayNotHasKey('state', $item);

        // The run itself tells its number and asset
        $response = $client->request('GET', '/workflows/'.$ingest2, [
            'headers' => $this->headers(KeycloakClientTestMock::USER_UID),
        ]);
        $this->assertResponseIsSuccessful();
        $data = $response->toArray();
        $this->assertSame(2, $data['number']);
        $this->assertSame($asset->getId(), $data['asset']['id']);
    }

    public function testAnAssociativeAssetFilterOnlyListsTheCheckedAssets(): void
    {
        $asset = $this->createAsset(['ownerId' => KeycloakClientTestMock::USER_UID]);
        $otherAsset = $this->createAsset();
        $this->addUserOnWorkspace(KeycloakClientTestMock::USER_UID, $asset->getWorkspaceId());

        $ingest1 = $this->startWorkflow($asset, 'asset-ingest');
        $update1 = $this->startWorkflow($asset, 'attributes-update');
        $ingest2 = $this->startWorkflow($asset, 'asset-ingest');
        $this->startWorkflow($otherAsset, 'asset-ingest');

        $client = static::createClient();

        $response = $client->request('GET', '/workflows', [
            'query' => ['asset' => ['x' => '/assets/'.$asset->getId()]],
            'headers' => $this->headers(KeycloakClientTestMock::USER_UID),
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertEqualsCanonicalizing([$ingest2, $update1, $ingest1], array_column($response->toArray()['member'], 'id'));

        $response = $client->request('GET', '/workflows', [
            'query' => ['asset' => ['x' => $asset->getId(), 'y' => $otherAsset->getId()]],
            'headers' => $this->headers(KeycloakClientTestMock::USER_UID),
        ]);
        $this->assertResponseIsSuccessful();
        $this->assertCount(0, $response->toArray()['member']);
    }

    /**
     * A run of the workflow named $name, with its dates and status set in the columns the list reads.
     *
     * @param array{asset?: Asset, event?: WorkflowEvent, task?: string, startedAt?: string, endedAt?: string, status?: int} $options
     */
    private function createRun(string $name, array $options = []): string
    {
        /** @var StateRepositoryInterface $stateRepository */
        $stateRepository = self::getContainer()->get(StateRepositoryInterface::class);
        $asset = $options['asset'] ?? null;
        $event = $options['event'] ?? (null !== $asset ? AssetIngestWorkflowEvent::createEvent($asset) : new WorkflowEvent('test'));
        $context = isset($options['task']) ? [WorkspaceAssetIngester::CONTEXT_OPERATION_TASK_ID => $options['task']] : [];

        $state = new ModelWorkflowState($stateRepository, $name, $event, null, $context);
        $stateRepository->persistWorkflowState($state);

        $status = $options['status'] ?? ModelWorkflowState::STATUS_STARTED;
        $endedAt = $options['endedAt'] ?? (ModelWorkflowState::STATUS_STARTED === $status ? null : 'now');
        self::getEntityManager()->getConnection()->update('workflow_state', [
            'status' => $status,
            'started_at' => new \DateTimeImmutable($options['startedAt'] ?? 'now')->format('Y-m-d H:i:s'),
            'ended_at' => null !== $endedAt ? new \DateTimeImmutable($endedAt)->format('Y-m-d H:i:s') : null,
        ], ['id' => $state->getId()]);

        return $state->getId();
    }

    /**
     * @param array<string, mixed> $query
     *
     * @return string[] the IDs of the listed runs, in their order
     */
    private function listRuns(array $query, string $userId = KeycloakClientTestMock::ADMIN_UID, ?Client $client = null): array
    {
        self::getEntityManager()->clear();
        $response = ($client ?? static::createClient())->request('GET', '/workflows', [
            'query' => $query,
            'headers' => $this->headers($userId),
        ]);
        $this->assertResponseIsSuccessful();

        return array_column($response->toArray()['member'], 'id');
    }

    public function testTheRunsAreFilteredByTypeWorkspaceTaskStatusAndStartDate(): void
    {
        $workspace = $this->createWorkspace();
        $otherWorkspace = $this->createWorkspace(['name' => 'Other', 'slug' => 'other']);
        $asset = $this->createAsset(['workspace' => $workspace]);
        $otherAsset = $this->createAsset(['workspace' => $otherWorkspace]);
        $taskId = '0c7a1e52-5b0f-4c5e-9a43-6f2a4f1d8e01';

        $ingest = $this->createRun('asset-ingest:'.$workspace->getId(), [
            'asset' => $asset,
            'task' => $taskId,
            'startedAt' => '-3 hours',
            'status' => ModelWorkflowState::STATUS_SUCCESS,
        ]);
        $update = $this->createRun('attributes-update:'.$workspace->getId(), [
            'event' => AttributeUpdateWorkflowEvent::createEvent([], $asset->getId(), $workspace->getId()),
            'startedAt' => '-2 hours',
        ]);
        $otherIngest = $this->createRun('asset-ingest:'.$otherWorkspace->getId(), [
            'asset' => $otherAsset,
            'task' => $taskId,
            'startedAt' => '-1 hour',
            'status' => ModelWorkflowState::STATUS_FAILURE,
        ]);
        // The workspace is an input of the event, not a suffix of the name
        $upload = $this->createRun('incoming-uploader-file', [
            'event' => new WorkflowEvent(IncomingUploaderFileWorkflowEvent::EVENT, ['workspaceId' => $otherWorkspace->getId()]),
            'startedAt' => '-10 days',
        ]);

        $this->assertSame([$otherIngest, $update, $ingest, $upload], $this->listRuns([]));
        $this->assertSame([$otherIngest, $ingest], $this->listRuns(['type' => 'asset-ingest']));
        $this->assertSame([$otherIngest, $update, $ingest], $this->listRuns(['type' => ['asset-ingest', 'attributes-update']]));
        $this->assertSame([], $this->listRuns(['type' => 'asset']));
        $this->assertSame([$otherIngest, $upload], $this->listRuns(['workspace' => $otherWorkspace->getId()]));
        $this->assertSame([$otherIngest, $ingest], $this->listRuns(['operationTask' => $taskId]));
        $this->assertSame([$otherIngest], $this->listRuns(['operationTask' => $taskId, 'status' => ModelWorkflowState::STATUS_FAILURE]));
        $this->assertSame([$otherIngest, $update], $this->listRuns(['startedAt' => ['after' => new \DateTimeImmutable('-150 minutes')->format(\DATE_ATOM)]]));
        $this->assertSame([$update, $ingest, $upload], $this->listRuns(['startedAt' => ['before' => new \DateTimeImmutable('-90 minutes')->format(\DATE_ATOM)]]));
        $this->assertSame([$ingest], $this->listRuns([
            'workspace' => $workspace->getId(),
            'type' => 'asset-ingest',
            'startedAt' => [
                'after' => new \DateTimeImmutable('-5 hours')->format(\DATE_ATOM),
                'before' => new \DateTimeImmutable('-1 hour')->format(\DATE_ATOM),
            ],
        ]));

        $response = static::createClient()->request('GET', '/workflows', [
            'headers' => $this->headers(KeycloakClientTestMock::ADMIN_UID),
        ]);
        $items = array_column($response->toArray()['member'], null, 'id');
        $this->assertSame('asset-ingest', $items[$ingest]['type']);
        $this->assertSame($workspace->getId(), $items[$ingest]['workspaceId']);
        $this->assertSame($taskId, $items[$ingest]['operationTaskId']);
        $this->assertSame('incoming-uploader-file', $items[$upload]['type']);
        $this->assertSame($otherWorkspace->getId(), $items[$upload]['workspaceId']);
        $this->assertArrayNotHasKey('operationTaskId', $items[$update]);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function getInvalidQueries(): iterable
    {
        yield 'start date' => [['startedAt' => ['after' => 'yesterday-ish']]];
        yield 'end of the start dates' => [['startedAt' => ['before' => '2026-13-45']]];
        yield 'workspace' => [['workspace' => 'not-a-uuid']];
        yield 'operation task' => [['operationTask' => 'not-a-uuid']];
        yield 'order on the start' => [['order' => ['startedAt' => 'random']]];
        yield 'order on the end' => [['order' => ['endedAt' => 'up']]];
    }

    /**
     * @param array<string, mixed> $query
     */
    #[DataProvider('getInvalidQueries')]
    public function testAnInvalidFilterOrOrderIsRejected(array $query): void
    {
        $response = static::createClient()->request('GET', '/workflows', [
            'query' => $query,
            'headers' => $this->headers(KeycloakClientTestMock::ADMIN_UID),
        ]);

        $this->assertContains($response->getStatusCode(), [400, 422]);
    }

    public function testTheRunsAreSortedByStartOrEndInBothDirections(): void
    {
        // Ended in another order than they started
        $first = $this->createRun('test', ['startedAt' => '-3 hours', 'endedAt' => '-10 minutes', 'status' => ModelWorkflowState::STATUS_SUCCESS]);
        $second = $this->createRun('test', ['startedAt' => '-2 hours', 'endedAt' => '-100 minutes', 'status' => ModelWorkflowState::STATUS_FAILURE]);
        $third = $this->createRun('test', ['startedAt' => '-1 hour', 'endedAt' => '-50 minutes', 'status' => ModelWorkflowState::STATUS_SUCCESS]);

        $this->assertSame([$third, $second, $first], $this->listRuns(['order' => ['startedAt' => 'desc']]));
        $this->assertSame([$first, $second, $third], $this->listRuns(['order' => ['startedAt' => 'asc']]));
        $this->assertSame([$first, $third, $second], $this->listRuns(['order' => ['endedAt' => 'desc']]));
        $this->assertSame([$second, $third, $first], $this->listRuns(['order' => ['endedAt' => 'asc']]));
    }

    public function testThePagesNeitherRepeatNorSkipRunsOfTheSameSecond(): void
    {
        $ids = [];
        for ($i = 0; $i < 5; ++$i) {
            $ids[] = $this->createRun('test', ['startedAt' => '2026-06-01 10:00:00', 'endedAt' => '2026-06-01 11:00:00', 'status' => ModelWorkflowState::STATUS_SUCCESS]);
        }

        $client = static::createClient();
        foreach (['startedAt', 'endedAt'] as $field) {
            $pages = [];
            foreach (['desc', 'asc'] as $direction) {
                $listed = [];
                for ($page = 1; $page <= 3; ++$page) {
                    $listed = [...$listed, ...$this->listRuns(['order' => [$field => $direction], 'limit' => 2, 'page' => $page], client: $client)];
                }
                $this->assertCount(5, $listed, $field.' '.$direction);
                $this->assertEqualsCanonicalizing($ids, $listed, $field.' '.$direction);
                $pages[$direction] = $listed;
            }
            $this->assertSame(array_reverse($pages['desc']), $pages['asc'], $field);
        }
    }

    public function testTheFiltersNeverWidenTheRunsOfANonAdmin(): void
    {
        $taskId = '0c7a1e52-5b0f-4c5e-9a43-6f2a4f1d8e02';
        $asset = $this->createAsset(['ownerId' => KeycloakClientTestMock::USER_UID]);
        $this->addUserOnWorkspace(KeycloakClientTestMock::USER_UID, $asset->getWorkspaceId());
        $otherWorkspace = $this->createWorkspace(['name' => 'Other', 'slug' => 'other']);
        $otherAsset = $this->createAsset(['workspace' => $otherWorkspace]);

        $mine = $this->createRun('asset-ingest:'.$asset->getWorkspaceId(), ['asset' => $asset, 'task' => $taskId]);
        $this->createRun('asset-ingest:'.$asset->getWorkspaceId(), ['asset' => $asset]);
        $this->createRun('asset-ingest:'.$otherWorkspace->getId(), ['asset' => $otherAsset, 'task' => $taskId]);

        $this->assertSame([], $this->listRuns(['operationTask' => $taskId], KeycloakClientTestMock::USER_UID));
        $this->assertSame([], $this->listRuns(['workspace' => $otherWorkspace->getId()], KeycloakClientTestMock::USER_UID));
        $this->assertSame([], $this->listRuns(['type' => 'asset-ingest'], KeycloakClientTestMock::USER_UID));
        $this->assertSame([], $this->listRuns([
            'asset' => $asset->getId(),
            'workspace' => $otherWorkspace->getId(),
        ], KeycloakClientTestMock::USER_UID));
        $this->assertSame([$mine], $this->listRuns([
            'asset' => $asset->getId(),
            'operationTask' => $taskId,
        ], KeycloakClientTestMock::USER_UID));
    }

    public function testARunningRunTellsItsProgress(): void
    {
        /** @var StateRepositoryInterface $stateRepository */
        $stateRepository = self::getContainer()->get(StateRepositoryInterface::class);
        // border, then uploader_ack and assign_file_to_asset (config/workflows/incoming-uploader-file.yaml)
        $event = new WorkflowEvent(IncomingUploaderFileWorkflowEvent::EVENT, ['assetId' => 'x']);
        $running = $this->createRun('incoming-uploader-file', ['event' => $event]);
        $stateRepository->persistJobState(new JobState($running, 'border', JobState::STATUS_SUCCESS));
        $stateRepository->persistJobState(new JobState($running, 'uploader_ack', JobState::STATUS_RUNNING));
        // Failed, then rerun
        $stateRepository->persistJobState(new JobState($running, 'assign_file_to_asset', JobState::STATUS_FAILURE, null, 0));
        $stateRepository->persistJobState(new JobState($running, 'assign_file_to_asset', JobState::STATUS_TRIGGERED, null, 1));
        $ended = $this->createRun('incoming-uploader-file', ['event' => $event, 'status' => ModelWorkflowState::STATUS_SUCCESS]);
        $stateRepository->persistJobState(new JobState($ended, 'border', JobState::STATUS_SUCCESS));
        // No such definition
        $unknown = $this->createRun('test');
        self::getEntityManager()->clear();

        $response = static::createClient()->request('GET', '/workflows', [
            'headers' => $this->headers(KeycloakClientTestMock::ADMIN_UID),
        ]);
        $this->assertResponseIsSuccessful();
        $items = array_column($response->toArray()['member'], null, 'id');

        $this->assertSame([
            'total' => 3,
            'done' => 1,
            'failed' => 0,
            'running' => ['uploader_ack', 'assign_file_to_asset'],
        ], array_filter($items[$running]['progress'], static fn (string $key): bool => !str_starts_with($key, '@'), ARRAY_FILTER_USE_KEY));
        $this->assertArrayNotHasKey('progress', $items[$ended]);
        $this->assertArrayNotHasKey('progress', $items[$unknown]);
    }

    public function testTheQueriesOfAPageDoNotGrowWithIt(): void
    {
        $workspace = $this->createWorkspace();
        /** @var StateRepositoryInterface $stateRepository */
        $stateRepository = self::getContainer()->get(StateRepositoryInterface::class);
        for ($i = 0; $i < 10; ++$i) {
            $asset = $this->createAsset(['workspace' => $workspace]);
            $status = 0 === $i % 2 ? ModelWorkflowState::STATUS_STARTED : ModelWorkflowState::STATUS_SUCCESS;
            $id = $this->createRun('incoming-uploader-file', [
                'event' => new WorkflowEvent(IncomingUploaderFileWorkflowEvent::EVENT, ['assetId' => $asset->getId()]),
                'status' => $status,
                'startedAt' => sprintf('-%d minutes', $i),
            ]);
            $stateRepository->persistJobState(new JobState($id, 'border', JobState::STATUS_SUCCESS));
            $this->createRun('asset-ingest:'.$workspace->getId(), [
                'asset' => $asset,
                'status' => $status,
                'startedAt' => sprintf('-%d minutes -30 seconds', $i),
            ]);
        }

        $client = static::createClient();
        // The first request of the kernel runs queries of its own
        $this->countQueries($client, 10);

        $small = $this->countQueries($client, 2);
        $large = $this->countQueries($client, 10);

        $this->assertSame($small, $large, sprintf('2 runs: %d queries, 10 runs: %d queries', $small, $large));
    }

    private function countQueries(Client $client, int $limit): int
    {
        self::getEntityManager()->clear();
        $client->enableProfiler();
        $response = $client->request('GET', '/workflows', [
            'query' => ['limit' => $limit],
            'headers' => $this->headers(KeycloakClientTestMock::ADMIN_UID),
        ]);
        $this->assertResponseIsSuccessful();
        $items = $response->toArray()['member'];
        $this->assertCount($limit, $items);
        $this->assertNotEmpty(array_filter(array_column($items, 'progress')));
        $this->assertNotEmpty(array_filter(array_column($items, 'assetId')));

        /** @var DoctrineDataCollector $collector */
        $collector = $client->getProfile()->getCollector('db');
        $sql = array_merge(...array_map(
            static fn (array $queries): array => array_column($queries, 'sql'),
            array_values($collector->getQueries()),
        ));
        $this->assertNotEmpty(preg_grep('#^SELECT count\(#i', $sql), 'The total is counted');
        $this->assertEmpty(preg_grep('#count\(\s*distinct#i', $sql), 'The total is counted without DISTINCT');

        return $collector->getQueryCount();
    }
}
