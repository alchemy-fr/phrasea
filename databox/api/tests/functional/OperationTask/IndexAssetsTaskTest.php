<?php

declare(strict_types=1);

namespace App\Tests\Functional\OperationTask;

use App\Entity\Admin\OperationTask;
use App\Entity\Core\Workspace;
use App\OperationTask\OperationTaskManager;
use App\OperationTask\Task\IndexAssetsTask;
use App\Tests\Functional\AbstractSearchTestCase;
use Elastica\Document;
use Elastica\Query;
use Ramsey\Uuid\Uuid;

class IndexAssetsTaskTest extends AbstractSearchTestCase
{
    private Workspace $workspaceA;
    private Workspace $workspaceB;
    private string $assetId;
    private string $orphanA;
    private string $orphanB;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();

        $this->workspaceA = $this->createWorkspace(['name' => 'A', 'slug' => 'a']);
        $this->workspaceB = $this->createWorkspace(['name' => 'B', 'slug' => 'b']);
        $this->assetId = $this->createAsset(['workspace' => $this->workspaceA])->getId();
        self::populateSearchIndices();

        $this->orphanA = $this->addOrphanDocument($this->workspaceA->getId());
        $this->orphanB = $this->addOrphanDocument($this->workspaceB->getId());
    }

    public function testRemovesTheOrphanDocumentsOfTheWorkspace(): void
    {
        $task = $this->runTask(['workspaceId' => $this->workspaceA->getId()]);

        $this->assertSame($this->sorted([$this->assetId, $this->orphanB]), $this->getIndexedIds());
        $this->assertSame(OperationTask::STATUS_COMPLETED, $task->getStatus());
        $this->assertStringContainsString('Removed 1 orphan document(s) from the index.', $task->getOutput());
    }

    public function testRemovesEveryOrphanDocumentWithoutPayload(): void
    {
        $task = $this->runTask([]);

        $this->assertSame($this->sorted([$this->assetId]), $this->getIndexedIds());
        $this->assertSame(OperationTask::STATUS_COMPLETED, $task->getStatus());
        $this->assertStringContainsString('Removed 2 orphan document(s) from the index.', $task->getOutput());
    }

    public function testRemovesOnlyTheGivenOrphanDocument(): void
    {
        $task = $this->runTask(['assetId' => $this->orphanB]);

        $this->assertSame($this->sorted([$this->assetId, $this->orphanA]), $this->getIndexedIds());
        $this->assertSame(OperationTask::STATUS_COMPLETED, $task->getStatus());
        $this->assertStringContainsString('Removed 1 orphan document(s) from the index.', $task->getOutput());
    }

    public function testRemovesTheOrphanDocumentsOfAWorkspaceWithoutAsset(): void
    {
        $task = $this->runTask(['workspaceId' => $this->workspaceB->getId()]);

        $this->assertSame($this->sorted([$this->assetId, $this->orphanA]), $this->getIndexedIds());
        $this->assertSame(OperationTask::STATUS_COMPLETED, $task->getStatus());
        $this->assertStringContainsString('Removed 1 orphan document(s) from the index.', $task->getOutput());
    }

    private function addOrphanDocument(string $workspaceId): string
    {
        $index = self::$documentIndices['asset'];
        $id = Uuid::uuid4()->toString();
        $source = $index->getDocument($this->assetId)->getData();
        $source['workspaceId'] = $workspaceId;
        $index->addDocument(new Document($id, $source));
        $index->refresh();

        return $id;
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function runTask(array $payload): OperationTask
    {
        $em = self::getEntityManager();
        $task = new OperationTask();
        $task->setOwnerId('custom_owner');
        $task->setTask(IndexAssetsTask::getName());
        $task->setPayload($payload);
        $em->persist($task);
        $em->flush();

        self::getService(OperationTaskManager::class)->handleTask($task);

        return $em->find(OperationTask::class, $task->getId());
    }

    /**
     * @return string[]
     */
    private function getIndexedIds(): array
    {
        $index = self::$documentIndices['asset'];
        $index->refresh();
        $query = new Query(new Query\MatchAll());
        $query->setSize(100);
        $ids = array_map(
            static fn ($result): string => (string) $result->getId(),
            $index->search($query)->getResults(),
        );

        return $this->sorted($ids);
    }

    /**
     * @param string[] $ids
     *
     * @return string[]
     */
    private function sorted(array $ids): array
    {
        sort($ids);

        return $ids;
    }
}
