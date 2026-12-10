<?php

declare(strict_types=1);

namespace App\Tests\Functional\Integration\Rendition;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\StorageBundle\Storage\FileStorageManager;
use Alchemy\Workflow\Executor\EnvContainer;
use Alchemy\Workflow\Executor\JobExecutionContext;
use Alchemy\Workflow\Executor\RunContext;
use Alchemy\Workflow\State\Inputs;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\Outputs;
use Alchemy\Workflow\State\Repository\MemoryStateRepository;
use Alchemy\Workflow\State\WorkflowState;
use App\Entity\Core\Asset;
use App\Entity\Core\File;
use App\Entity\Core\RenditionDefinition;
use App\Entity\Core\Workspace;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Core\Rendition\RenditionBuildAction;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Rendition\RenditionTestTrait;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\Process\ExecutableFinder;

/**
 * The build errors of a rendition are counted against its definition, never against the
 * rendition integration of the workspace, which keeps building the other renditions.
 */
final class RenditionBuildActionTest extends AbstractDataboxTestCase
{
    use RenditionTestTrait;

    // An audio output in the image section: every image fails in the ffmpeg module
    private const string MISCONFIGURED_BUILD = <<<'YAML'
image:
    transformations:
        -
            module: imagine
            options:
                filters:
                    thumbnail:
                        size: [100, 100]
        -
            module: ffmpeg
            options:
                format: audio-mp3
YAML;

    public function testTheDefinitionIsDisabledAfterThreeErrors(): void
    {
        if (null === new ExecutableFinder()->find('ffmpeg')) {
            $this->markTestSkipped('ffmpeg is not available');
        }

        [$workspace, $defaults] = $this->createWorkspaceWithDefaults('rendition-errors', KeycloakClientTestMock::USER_UID);
        $definition = $this->createRenditionDefinition($workspace, $this->createRenditionPolicy($workspace, 'low'), 'Low res', [
            'buildMode' => RenditionDefinition::BUILD_MODE_CUSTOM,
            'definition' => self::MISCONFIGURED_BUILD,
        ]);
        $asset = $this->createAssetWithStoredSource($workspace);
        $integration = $defaults->integrations['rendition'];
        $inputs = [
            'assetId' => $asset->getId(),
            'definition' => $definition->getId(),
            'integrationId' => $integration->getId(),
        ];

        $action = self::getService(RenditionBuildAction::class);
        for ($i = 0; $i < 3; ++$i) {
            try {
                $action->handle($this->createRunContext($inputs));
                $this->fail('The build must fail');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('Module "ffmpeg" cannot take a file of family "image" as input', $e->getMessage());
            }
        }

        $em = self::getEntityManager();
        $em->clear();
        $definition = $em->find(RenditionDefinition::class, $definition->getId());
        $this->assertSame(3, $definition->getErrorCount());
        $this->assertFalse($definition->isEnabled());

        $integration = $em->find(WorkspaceIntegration::class, $integration->getId());
        $this->assertTrue($integration->isEnabled());
        $this->assertSame([], $integration->getLastErrors());

        $context = new JobExecutionContext(
            new WorkflowState(new MemoryStateRepository(), 'workflow', null),
            new JobState('workflow-id', 'job-id', JobState::STATUS_TRIGGERED),
            new NullOutput(),
            new EnvContainer(),
            new Inputs($inputs),
        );
        $this->assertFalse($action->evaluateIf($context));
        $this->assertSame(RenditionBuildAction::SKIP_DEFINITION_DISABLED, $context->getSkipReason());
    }

    /**
     * @param array<string, mixed> $inputs
     */
    private function createRunContext(array $inputs): RunContext
    {
        return new RunContext(
            new JobState('workflow-id', 'job-id', JobState::STATUS_RUNNING),
            new NullOutput(),
            new Inputs($inputs),
            new EnvContainer(),
            new Outputs(),
        );
    }

    private function createAssetWithStoredSource(Workspace $workspace): Asset
    {
        $em = self::getEntityManager();
        $path = sprintf('test/%s.png', uniqid());
        self::getService(FileStorageManager::class)->store($path, (string) file_get_contents(__DIR__.'/../../../fixtures/files/alchemy.png'));

        $file = new File();
        $file->setWorkspace($workspace);
        $file->setStorage(File::STORAGE_S3_MAIN);
        $file->setPath($path);
        $file->setType('image/png');
        $file->setOriginalName('alchemy.png');
        $file->setExtension('png');
        $file->setSize((int) filesize(__DIR__.'/../../../fixtures/files/alchemy.png'));
        $em->persist($file);

        $asset = $this->createAsset(['workspace' => $workspace, 'no_flush' => true]);
        $asset->setSource($file);
        $em->flush();

        return $asset;
    }
}
