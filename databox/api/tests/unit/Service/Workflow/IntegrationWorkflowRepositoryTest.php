<?php

declare(strict_types=1);

namespace App\Tests\Unit\Service\Workflow;

use Alchemy\Workflow\Event\WorkflowEvent;
use Alchemy\Workflow\Loader\YamlLoader;
use Alchemy\Workflow\Repository\FileWorkflowRepository;
use App\Consumer\WorkerQueue;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Ai\Describer\AiDescriberIntegration;
use App\Integration\Core\ContentCheck\ContentCheckAction;
use App\Integration\Core\ContentCheck\ContentCheckIntegration;
use App\Integration\Core\ReadMetadata\ReadMetadataIntegration;
use App\Integration\Core\Similarity\SimilarityIntegration;
use App\Integration\Env\EnvResolver;
use App\Integration\IntegrationConfig;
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
 * The jobs of the ingest runs: the import job, and the integration jobs ordered by their needs.
 */
final class IntegrationWorkflowRepositoryTest extends TestCase
{
    private const string WORKSPACE_ID = 'ws-id';

    private FileWorkflowRepository $files;

    protected function setUp(): void
    {
        $this->files = new FileWorkflowRepository([dirname(__DIR__, 4).'/config/workflows'], new YamlLoader());
    }

    public function testImportJobIsPrependedWhenTheSourceIsToBeImported(): void
    {
        $workflow = $this->createRepository()->loadWorkflowByName(AssetIngestWorkflowEvent::getWorkflowName(self::WORKSPACE_ID), self::createEvent(true));

        $this->assertSame([ImportSourceFileAction::JOB_ID], $workflow->getJobIds());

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
        $workflow = $this->createRepository()->loadWorkflowByName(AssetIngestWorkflowEvent::getWorkflowName(self::WORKSPACE_ID), $event);

        $this->assertSame([], $workflow->getJobIds());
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

    public function testDefinitionFromTheFileHasNoJob(): void
    {
        $this->createRepository()->loadWorkflowByName(AssetIngestWorkflowEvent::getWorkflowName(self::WORKSPACE_ID), self::createEvent(true));

        $root = $this->files->loadWorkflowByName(AssetIngestWorkflowEvent::WORKFLOW_NAME);
        $this->assertSame([], $root->getJobIds());
    }

    public function testDispatchedWorkflowFollowsTheEvent(): void
    {
        $repository = $this->createRepository();

        [$workflow] = $repository->getWorkflowsByEvent(self::createEvent(false));
        $this->assertSame(AssetIngestWorkflowEvent::getWorkflowName(self::WORKSPACE_ID), $workflow->getName());
        $this->assertSame([], $workflow->getJobIds());

        [$workflow] = $repository->getWorkflowsByEvent(self::createEvent(true));
        $this->assertSame([ImportSourceFileAction::JOB_ID], $workflow->getJobIds());
    }

    public function testIntegrationsRunAfterTheContentCheckTheyNeed(): void
    {
        $contentCheck = self::createWorkspaceIntegration(ContentCheckIntegration::NAME);
        $readMetadata = self::createWorkspaceIntegration(ReadMetadataIntegration::NAME);
        $readMetadata->getNeeds()->add($contentCheck);
        $repository = $this->createRepository($contentCheck, $readMetadata);

        $contentCheckJobId = ContentCheckIntegration::NAME.':'.$contentCheck->getId();
        $extractJobId = ReadMetadataIntegration::NAME.':'.$readMetadata->getId().':extract';
        $initializeJobId = ReadMetadataIntegration::NAME.':'.$readMetadata->getId().':initialize_attributes';

        $workflow = $repository->loadWorkflowByName(AssetIngestWorkflowEvent::getWorkflowName(self::WORKSPACE_ID), self::createEvent(true));
        $this->assertSame([ImportSourceFileAction::JOB_ID, $contentCheckJobId, $extractJobId, $initializeJobId], $workflow->getJobIds());
        $contentCheckJob = $workflow->getJob($contentCheckJobId);
        $this->assertSame([ImportSourceFileAction::JOB_ID], $contentCheckJob->getNeeds()->getArrayCopy());
        $this->assertSame([$contentCheckJobId], $workflow->getJob($extractJobId)->getNeeds()->getArrayCopy());
        $this->assertSame([$extractJobId], $workflow->getJob($initializeJobId)->getNeeds()->getArrayCopy());

        $this->assertSame(ContentCheckAction::class.'::evaluateIf', $contentCheckJob->getIf());
        $this->assertTrue($contentCheckJob->isContinueOnSkip(), 'a check that does not run does not block the integrations needing it');
        $this->assertTrue($contentCheckJob->isContinueOnError(), 'a refusal does not stop the other jobs');
        $this->assertNull($contentCheckJob->getQueue());
        $this->assertSame(ContentCheckAction::class, $contentCheckJob->getSteps()->getArrayCopy()[0]->getUses());

        $workflow = $repository->loadWorkflowByName(AssetIngestWorkflowEvent::getWorkflowName(self::WORKSPACE_ID), self::createEvent(false));
        $this->assertSame([], $workflow->getJob($contentCheckJobId)->getNeeds()->getArrayCopy());
        $this->assertSame([$contentCheckJobId], $workflow->getJob($extractJobId)->getNeeds()->getArrayCopy());
    }

    public function testIntegrationsWithoutTheContentCheckDoNotWaitForIt(): void
    {
        $contentCheck = self::createWorkspaceIntegration(ContentCheckIntegration::NAME);
        $readMetadata = self::createWorkspaceIntegration(ReadMetadataIntegration::NAME);

        $workflow = $this->createRepository($contentCheck, $readMetadata)
            ->loadWorkflowByName(AssetIngestWorkflowEvent::getWorkflowName(self::WORKSPACE_ID), self::createEvent(false));

        $this->assertSame([], $workflow->getJob(ReadMetadataIntegration::NAME.':'.$readMetadata->getId().':extract')->getNeeds()->getArrayCopy());
    }

    /**
     * The examples of the describer are found from the embedding of the asset: the Similarity
     * integration, declared in its needs, computes it first.
     */
    public function testTheDescriberNeedingTheSimilarityRunsAfterTheEmbedding(): void
    {
        $similarity = self::createWorkspaceIntegration(SimilarityIntegration::NAME);
        $describer = self::createWorkspaceIntegration(AiDescriberIntegration::NAME, ['processIncoming' => true]);
        $describer->getNeeds()->add($similarity);
        $other = self::createWorkspaceIntegration(AiDescriberIntegration::NAME, ['processIncoming' => true]);

        $workflow = $this->createRepository($similarity, $describer, $other)
            ->loadWorkflowByName(AssetIngestWorkflowEvent::getWorkflowName(self::WORKSPACE_ID), self::createEvent(false));

        $similarityJobId = SimilarityIntegration::NAME.':'.$similarity->getId();
        $this->assertSame([$similarityJobId], $workflow->getJob(AiDescriberIntegration::NAME.':'.$describer->getId())->getNeeds()->getArrayCopy());
        $this->assertSame([], $workflow->getJob(AiDescriberIntegration::NAME.':'.$other->getId())->getNeeds()->getArrayCopy());
    }

    public function testNoContentCheckJobOutsideTheIngest(): void
    {
        $contentCheck = self::createWorkspaceIntegration(ContentCheckIntegration::NAME);

        $workflow = $this->createRepository($contentCheck)->loadWorkflowByName('attributes-update:'.self::WORKSPACE_ID);

        $this->assertSame([], $workflow->getJobIds());
    }

    private function createRepository(WorkspaceIntegration ...$workspaceIntegrations): IntegrationWorkflowRepository
    {
        $repository = $this->createStub(EntityRepository::class);
        $repository->method('findBy')->willReturn($workspaceIntegrations);
        $em = $this->createStub(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        $integrations = [
            ContentCheckIntegration::NAME => new ContentCheckIntegration(),
            ReadMetadataIntegration::NAME => new ReadMetadataIntegration(),
            SimilarityIntegration::NAME => new \ReflectionClass(SimilarityIntegration::class)->newInstanceWithoutConstructor(),
            AiDescriberIntegration::NAME => new \ReflectionClass(AiDescriberIntegration::class)->newInstanceWithoutConstructor(),
        ];
        $envResolver = new \ReflectionClass(EnvResolver::class)->newInstanceWithoutConstructor();
        $integrationManager = $this->createStub(IntegrationManager::class);
        $integrationManager->method('getIntegrationConfiguration')->willReturnCallback(
            static fn (WorkspaceIntegration $workspaceIntegration): IntegrationConfig => new IntegrationConfig(
                $workspaceIntegration->getConfig(),
                $workspaceIntegration,
                $integrations[$workspaceIntegration->getIntegration()] ?? throw new \LogicException('Unexpected integration'),
                $envResolver,
            ),
        );

        return new IntegrationWorkflowRepository(
            $em,
            $integrationManager,
            $this->files,
            // Only called on an integration error
            new \ReflectionClass(ExceptionNotifier::class)->newInstanceWithoutConstructor(),
            new NullLogger(),
        );
    }

    /**
     * @param array<string, mixed> $config
     */
    private static function createWorkspaceIntegration(string $integration, array $config = []): WorkspaceIntegration
    {
        $workspaceIntegration = new WorkspaceIntegration();
        $workspaceIntegration->setIntegration($integration);
        $workspaceIntegration->setConfig($config);

        return $workspaceIntegration;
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
