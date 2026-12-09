<?php

declare(strict_types=1);

namespace App\Tests\Functional\Integration\Core\TextExtraction;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\StorageBundle\Storage\FileStorageManager;
use Alchemy\Workflow\Executor\EnvContainer;
use Alchemy\Workflow\Executor\JobExecutionContext;
use Alchemy\Workflow\Executor\RunContext;
use Alchemy\Workflow\Model\OnEvent;
use Alchemy\Workflow\Model\Workflow;
use Alchemy\Workflow\State\Inputs;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\Outputs;
use App\Attribute\Type\BooleanAttributeType;
use App\Attribute\Type\TextareaAttributeType;
use App\Consumer\WorkerQueue;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\File;
use App\Entity\Core\Workspace;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Core\TextExtraction\TextExtractionAction;
use App\Integration\Core\TextExtraction\TextExtractionIntegration;
use App\Integration\IntegrationManager;
use App\Integration\WorkflowIntegrationInterface;
use App\Service\Workflow\Event\AssetIngestWorkflowEvent;
use App\Tests\Functional\AbstractDataboxTestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Output\NullOutput;

class TextExtractionIntegrationTest extends AbstractDataboxTestCase
{
    private const string DOCX = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    private Workspace $workspace;
    private AttributeDefinition $definition;

    public function testConfigurationIsValidated(): void
    {
        $this->setUpScene();
        $integrationManager = self::getService(IntegrationManager::class);

        $this->createAttributeDefinition(['workspace' => $this->workspace, 'name' => 'Title', 'slug' => 'title']);
        $this->createAttributeDefinition(['workspace' => $this->workspace, 'name' => 'Flag', 'slug' => 'flag', 'type' => BooleanAttributeType::NAME]);
        $this->createAttributeDefinition(['workspace' => $this->workspace, 'name' => 'Texts', 'slug' => 'texts', 'type' => TextareaAttributeType::NAME, 'multiple' => true]);
        $this->createAttributeDefinition(['workspace' => $this->workspace, 'name' => 'Translated', 'slug' => 'translated', 'type' => TextareaAttributeType::NAME, 'translatable' => true]);

        foreach ([
            [],
            ['attribute' => 'title'],
            ['attribute' => 'translated', 'locale' => 'fr'],
            ['languages' => ['eng', 'fra', 'chi_sim']],
        ] as $valid) {
            $integrationManager->validateIntegration($this->createIntegration($valid));
            $this->addToAssertionCount(1);
        }

        foreach ([
            ['attribute' => 'nope'],
            ['attribute' => 'flag'],
            ['attribute' => 'texts'],
            ['attribute' => 'translated'],
            ['languages' => ['english']],
            ['languages' => []],
            ['pdfOcrStrategy' => 'always'],
            ['maxPages' => 0],
            ['maxLength' => 10],
        ] as $invalid) {
            try {
                $integrationManager->validateIntegration($this->createIntegration($invalid));
                $this->fail('Expected an invalid configuration for '.json_encode($invalid));
            } catch (InvalidConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheJobRunsOnAssetIngestOnly(): void
    {
        $this->setUpScene();
        $config = self::getService(IntegrationManager::class)->getIntegrationConfiguration($this->createIntegration());
        $integration = $config->getIntegration();
        $this->assertInstanceOf(WorkflowIntegrationInterface::class, $integration);

        $ingest = new Workflow('ingest');
        $ingest->getOn()->offsetSet(AssetIngestWorkflowEvent::EVENT, new OnEvent(AssetIngestWorkflowEvent::EVENT));
        $jobs = iterator_to_array($integration->getWorkflowJobDefinitions($config, $ingest), false);
        $this->assertCount(1, $jobs);
        $this->assertSame(WorkerQueue::HEAVY_LOW, $jobs[0]->getQueue());
        $this->assertSame(TextExtractionAction::class.'::evaluateIf', $jobs[0]->getIf());

        $other = new Workflow('attributes_update');
        $other->getOn()->offsetSet('attributes_update', new OnEvent('attributes_update'));
        $this->assertSame([], iterator_to_array($integration->getWorkflowJobDefinitions($config, $other), false));
    }

    public function testTheTextIsWrittenAsAMachineValueAndRemovedWhenEmpty(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration(['languages' => ['eng', 'fra']]);
        $asset = $this->createAssetWithSource('report.docx', self::DOCX);
        $tika = $this->getTika();

        $tika->setContent("  Annual report   \n\n\n\n\nPage two\t \n");
        $this->runAction($asset, $integration);

        $requests = $tika->getRequests();
        $this->assertCount(1, $requests);
        $this->assertSame('http://tika:9998/rmeta/text', $requests[0]['url']);
        $this->assertSame(self::DOCX, $requests[0]['headers']['content-type']);
        $this->assertSame('eng+fra', $requests[0]['headers']['x-tika-ocrlanguage']);
        $values = $this->getValues($asset);
        $this->assertCount(1, $values);
        $this->assertSame("Annual report\n\nPage two", $values[0]->getValue());
        $this->assertSame(Attribute::ORIGIN_MACHINE, $values[0]->getOrigin());
        $this->assertSame(TextExtractionIntegration::NAME, $values[0]->getOriginVendor());
        $this->assertSame('v'.TextExtractionIntegration::VERSION, $values[0]->getOriginVendorContext());

        $tika->setContent("Updated\n");
        $this->runAction($asset, $integration);
        $values = $this->getValues($asset);
        $this->assertCount(1, $values);
        $this->assertSame('Updated', $values[0]->getValue());

        $tika->setContent(" \n ");
        $this->runAction($asset, $integration);
        $this->assertSame([], $this->getValues($asset));
    }

    public function testTheValueOfATranslatableAttributeIsWrittenInTheConfiguredLocale(): void
    {
        $this->setUpScene();
        $this->createAttributeDefinition(['workspace' => $this->workspace, 'name' => 'Translated', 'slug' => 'translated', 'type' => TextareaAttributeType::NAME, 'translatable' => true]);
        $integration = $this->createIntegration(['attribute' => 'translated', 'locale' => 'fr']);
        $asset = $this->createAssetWithSource('scan.png', 'image/png');

        $this->getTika()->setContent('Bonjour');
        $this->runAction($asset, $integration);

        $values = self::getEntityManager()->getRepository(Attribute::class)->findBy(['asset' => $asset->getId()]);
        $this->assertCount(1, $values);
        $this->assertSame('Bonjour', $values[0]->getValue());
        $this->assertSame('fr', $values[0]->getLocale());
    }

    public function testImagesAreSkippedWhenTheirOcrIsDisabled(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration(['ocrImages' => false]);
        $image = $this->createAssetWithSource('scan.png', 'image/png');
        $document = $this->createAssetWithSource('scan.pdf', 'application/pdf');

        $this->assertSkipped($image, $integration, 'OCR of the images is disabled');
        $this->assertRuns($document, $integration);

        $this->runAction($image, $integration);
        $this->assertSame([], $this->getTika()->getRequests(), 'Nothing is sent');
        $this->assertSame([], $this->getValues($image));
    }

    public function testFilesWithoutTextAreSkipped(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration();

        $this->assertSkipped($this->createAssetWithSource('clip.mp4', 'video/mp4'), $integration, 'has no text to extract');
        $this->assertSkipped($this->createAssetWithSource('logo.svg', 'image/svg+xml'), $integration, 'has no text to extract');
        $this->assertSkipped($this->createAsset(['workspace' => $this->workspace]), $integration, 'Asset has no source file');
        $this->assertRuns($this->createAssetWithSource('scan.jpg', 'image/jpeg'), $integration);
        $this->assertRuns($this->createAssetWithSource('sheet.ods', 'application/vnd.oasis.opendocument.spreadsheet'), $integration);
    }

    private function setUpScene(): void
    {
        $this->workspace = $this->getOrCreateDefaultWorkspace(['ownerId' => KeycloakClientTestMock::ADMIN_UID]);
        $this->definition = $this->createAttributeDefinition([
            'workspace' => $this->workspace,
            'name' => 'Content',
            'slug' => 'content',
            'type' => TextareaAttributeType::NAME,
        ]);
    }

    private function getTika(): TikaHttpClientMock
    {
        return self::getService(TikaHttpClientMock::class);
    }

    /**
     * @param array<string, mixed> $config
     */
    private function createIntegration(array $config = []): WorkspaceIntegration
    {
        $em = self::getEntityManager();

        $integration = new WorkspaceIntegration();
        $integration->setPublic(true);
        $integration->setWorkspace($this->workspace);
        $integration->setName('Text '.uniqid());
        $integration->setIntegration(TextExtractionIntegration::getName());
        $integration->setConfig(array_merge([
            'attribute' => 'content',
        ], $config));
        $integration->setOwnerId('custom_owner');
        $em->persist($integration);
        $em->flush();

        return $integration;
    }

    private function createAssetWithSource(string $name, string $type): Asset
    {
        $em = self::getEntityManager();
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $path = sprintf('test/%s.%s', uniqid(), $extension);
        $content = 'content of '.$name;
        self::getService(FileStorageManager::class)->store($path, $content);

        $file = new File();
        $file->setWorkspace($this->workspace);
        $file->setStorage(File::STORAGE_S3_MAIN);
        $file->setPath($path);
        $file->setType($type);
        $file->setOriginalName($name);
        $file->setExtension($extension);
        $file->setSize(strlen($content));
        $em->persist($file);

        $asset = $this->createAsset(['workspace' => $this->workspace, 'no_flush' => true]);
        $asset->setSource($file);
        $em->flush();

        return $asset;
    }

    private function runAction(Asset $asset, WorkspaceIntegration $integration): void
    {
        self::getService(TextExtractionAction::class)->handle(new RunContext(
            new JobState('workflow-id', 'job-id', JobState::STATUS_RUNNING),
            new NullOutput(),
            $this->createInputs($asset, $integration),
            new EnvContainer(),
            new Outputs(),
        ));
    }

    private function assertSkipped(Asset $asset, WorkspaceIntegration $integration, string $reason): void
    {
        $context = $this->createMock(JobExecutionContext::class);
        $context->method('getInputs')->willReturn($this->createInputs($asset, $integration));
        $context->expects($this->once())->method('setSkipReason')->with($this->stringContains($reason));

        $this->assertFalse(self::getService(TextExtractionAction::class)->evaluateIf($context));
    }

    private function assertRuns(Asset $asset, WorkspaceIntegration $integration): void
    {
        $context = $this->createMock(JobExecutionContext::class);
        $context->method('getInputs')->willReturn($this->createInputs($asset, $integration));
        $context->expects($this->never())->method('setSkipReason');

        $this->assertTrue(self::getService(TextExtractionAction::class)->evaluateIf($context));
    }

    private function createInputs(Asset $asset, WorkspaceIntegration $integration): Inputs
    {
        return new Inputs([
            'assetId' => $asset->getId(),
            'integrationId' => $integration->getId(),
        ]);
    }

    /**
     * @return Attribute[]
     */
    private function getValues(Asset $asset): array
    {
        $em = self::getEntityManager();
        $em->clear();

        return $em->getRepository(Attribute::class)->findBy([
            'asset' => $asset->getId(),
            'definition' => $this->definition->getId(),
        ]);
    }
}
