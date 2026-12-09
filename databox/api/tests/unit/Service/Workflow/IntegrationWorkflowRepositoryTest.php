<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Workflow;

use Alchemy\Workflow\Event\WorkflowEvent;
use Alchemy\Workflow\Loader\YamlLoader;
use Alchemy\Workflow\Repository\FileWorkflowRepository;
use App\Consumer\WorkerQueue;
use App\Integration\IntegrationManager;
use App\Notification\ExceptionNotifier;
use App\Service\Workflow\Action\ImportSourceFileAction;
use App\Service\Workflow\Event\AssetIngestWorkflowEvent;
use App\Service\Workflow\IntegrationWorkflowRepository;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;

/**
 * The import job of the ingest runs, in a workspace without integration.
 */
final class IntegrationWorkflowRepositoryTest extends TestCase
{
    private const string WORKSPACE_ID = 'ws-id';
    private const string CHECK_CONTENT_JOB_ID = 'check_content';

    private FileWorkflowRepository $files;
    private IntegrationWorkflowRepository $repository;

    protected function setUp(): void
    {
        $this->files = new FileWorkflowRepository([dirname(__DIR__, 4).'/config/workflows'], new YamlLoader());

        $workspaceIntegrations = $this->createStub(EntityRepository::class);
        $workspaceIntegrations->method('findBy')->willReturn([]);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($workspaceIntegrations);

        $this->repository = new IntegrationWorkflowRepository(
            $em,
            $this->createStub(IntegrationManager::class),
            $this->files,
            // Only called on an integration error
            new \ReflectionClass(ExceptionNotifier::class)->newInstanceWithoutConstructor(),
            new NullLogger(),
        );
    }

    public function testImportJobIsPrependedWhenTheSourceIsToBeImported(): void
    {
        $workflow = $this->repository->loadWorkflowByName(AssetIngestWorkflowEvent::getWorkflowName(self::WORKSPACE_ID), self::createEvent(true));

        $this->assertSame([ImportSourceFileAction::JOB_ID, self::CHECK_CONTENT_JOB_ID], $workflow->getJobIds());
        $this->assertSame([ImportSourceFileAction::JOB_ID], $workflow->getJob(self::CHECK_CONTENT_JOB_ID)->getNeeds()->getArrayCopy());

        $importJob = $workflow->getJob(ImportSourceFileAction::JOB_ID);
        $this->assertSame('Import source file', $importJob->getName());
        $this->assertSame([], $importJob->getNeeds()->getArrayCopy());
        $this->assertSame(ImportSourceFileAction::class.'::evaluateIf', $importJob->getIf());
        $this->assertTrue($importJob->isContinueOnSkip());
        $this->assertSame(WorkerQueue::HEAVY, $importJob->getQueue());
        $steps = $importJob->getSteps()->getArrayCopy();
        $this->assertCount(1, $steps);
        $this->assertSame(ImportSourceFileAction::class, $steps[0]->getUses());
    }

    #[DataProvider('provideRunsWithoutTheImportJob')]
    public function testNoImportJob(?WorkflowEvent $event): void
    {
        $workflow = $this->repository->loadWorkflowByName(AssetIngestWorkflowEvent::getWorkflowName(self::WORKSPACE_ID), $event);

        $this->assertSame([self::CHECK_CONTENT_JOB_ID], $workflow->getJobIds());
        $this->assertSame([], $workflow->getJob(self::CHECK_CONTENT_JOB_ID)->getNeeds()->getArrayCopy());
    }

    /**
     * @return iterable<string, array{WorkflowEvent|null}>
     */
    public static function provideRunsWithoutTheImportJob(): iterable
    {
        yield 'source not to import' => [self::createEvent(false)];
        yield 'run triggered before the input existed' => [self::createEvent(null)];
        yield 'no event' => [null];
    }

    public function testDefinitionFromTheFileIsLeftUntouched(): void
    {
        $this->repository->loadWorkflowByName(AssetIngestWorkflowEvent::getWorkflowName(self::WORKSPACE_ID), self::createEvent(true));

        $root = $this->files->loadWorkflowByName(AssetIngestWorkflowEvent::WORKFLOW_NAME);
        $this->assertSame([self::CHECK_CONTENT_JOB_ID], $root->getJobIds());
        $this->assertSame([], $root->getJob(self::CHECK_CONTENT_JOB_ID)->getNeeds()->getArrayCopy());

        $workflow = $this->repository->loadWorkflowByName(AssetIngestWorkflowEvent::getWorkflowName(self::WORKSPACE_ID), self::createEvent(false));
        $this->assertSame([], $workflow->getJob(self::CHECK_CONTENT_JOB_ID)->getNeeds()->getArrayCopy());
    }

    public function testDispatchedWorkflowFollowsTheEvent(): void
    {
        [$workflow] = $this->repository->getWorkflowsByEvent(self::createEvent(false));
        $this->assertSame(AssetIngestWorkflowEvent::getWorkflowName(self::WORKSPACE_ID), $workflow->getName());
        $this->assertSame([self::CHECK_CONTENT_JOB_ID], $workflow->getJobIds());

        [$workflow] = $this->repository->getWorkflowsByEvent(self::createEvent(true));
        $this->assertSame([ImportSourceFileAction::JOB_ID, self::CHECK_CONTENT_JOB_ID], $workflow->getJobIds());
    }

    private static function createEvent(?bool $importSource): WorkflowEvent
    {
        $inputs = [
            'assetId' => 'asset-id',
            'workspaceId' => self::WORKSPACE_ID,
        ];
        if (null !== $importSource) {
            $inputs[AssetIngestWorkflowEvent::IMPORT_SOURCE_INPUT] = $importSource;
        }

        return new WorkflowEvent(AssetIngestWorkflowEvent::EVENT, $inputs);
    }
}
