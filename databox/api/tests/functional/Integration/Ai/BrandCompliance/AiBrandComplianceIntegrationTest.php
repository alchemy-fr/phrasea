<?php

declare(strict_types=1);

namespace App\Tests\Functional\Integration\Ai\BrandCompliance;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\StorageBundle\Storage\FileStorageManager;
use Alchemy\Workflow\Executor\EnvContainer;
use Alchemy\Workflow\Executor\RunContext;
use Alchemy\Workflow\Model\OnEvent;
use Alchemy\Workflow\Model\Workflow;
use Alchemy\Workflow\State\Inputs;
use Alchemy\Workflow\State\JobState;
use Alchemy\Workflow\State\Outputs;
use App\Attribute\Type\EntityAttributeType;
use App\Attribute\Type\KeywordAttributeType;
use App\Attribute\Type\NumberAttributeType;
use App\Attribute\Type\TextareaAttributeType;
use App\Consumer\WorkerQueue;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\File;
use App\Entity\Core\Workspace;
use App\Entity\Integration\IntegrationData;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Ai\BrandCompliance\AiBrandComplianceIntegration;
use App\Integration\Ai\BrandCompliance\BrandComplianceCheckAction;
use App\Integration\Ai\BrandCompliance\BrandComplianceChecker;
use App\Integration\Ai\BrandCompliance\ComplianceScorer;
use App\Integration\Ai\Llm\LlmRefusalException;
use App\Integration\IntegrationManager;
use App\Integration\WorkflowIntegrationInterface;
use App\Service\Workflow\Event\AssetIngestWorkflowEvent;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Attribute\AttributeApiTestTrait;
use App\Tests\Functional\Integration\Ai\FakeLlmClientFactory;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Output\NullOutput;

class AiBrandComplianceIntegrationTest extends AbstractDataboxTestCase
{
    use AttributeApiTestTrait;

    private const array RULES = [
        ['name' => 'Logo integrity', 'instruction' => 'The logo must be fully visible, never cropped', 'weight' => 3],
        ['name' => 'Colors', 'instruction' => 'Only the brand colors are used'],
        ['name' => 'Legal mention', 'instruction' => 'The caption ends with the legal mention', 'blocking' => true],
    ];

    private Workspace $workspace;

    public function testConfigurationIsValidated(): void
    {
        $this->setUpScene();
        $integrationManager = self::getService(IntegrationManager::class);
        $reference = $this->createAssetWithSource('logo.png', 'image/png', self::createPng());
        $otherWorkspace = $this->createWorkspace(['name' => 'Other', 'slug' => 'other']);
        $foreign = $this->createAsset(['workspace' => $otherWorkspace]);
        $deleted = $this->createAssetWithSource('old.png', 'image/png', self::createPng());
        $deleted->setDeletedAt(new \DateTimeImmutable());
        self::getEntityManager()->flush();

        foreach ([
            [],
            ['provider' => 'ollama', 'apiKey' => null, 'model' => 'llava'],
            ['referenceAssets' => [['assetId' => $reference->getId(), 'label' => 'Official logo']]],
            ['scoreAttribute' => 'score', 'verdictAttribute' => 'verdict', 'failedRulesAttribute' => 'issues'],
            ['verdictAttribute' => 'status', 'failedRulesAttribute' => 'problems'],
            ['contextAttributes' => ['caption'], 'language' => 'fr', 'passThreshold' => 0],
        ] as $valid) {
            $integrationManager->validateIntegration($this->createIntegration($valid));
            $this->addToAssertionCount(1);
        }

        foreach ([
            ['rules' => []],
            ['rules' => [['name' => 'A', 'instruction' => 'x'], ['name' => ' a ', 'instruction' => 'y']]],
            ['rules' => [['name' => 'A']]],
            ['rules' => [['name' => 'A', 'instruction' => 'x', 'weight' => 11]]],
            ['rules' => array_map(static fn (int $i): array => ['name' => 'Rule '.$i, 'instruction' => 'x'], range(1, 51))],
            ['referenceAssets' => [['assetId' => 'not-an-id']]],
            ['referenceAssets' => [['assetId' => '018c4a2e-0000-7000-8000-000000000000']]],
            ['referenceAssets' => [['assetId' => $foreign->getId()]]],
            ['referenceAssets' => [['assetId' => $deleted->getId()]]],
            ['referenceAssets' => array_fill(0, 6, ['assetId' => $reference->getId()])],
            ['scoreAttribute' => 'verdict'],
            ['scoreAttribute' => 'nope'],
            ['verdictAttribute' => 'score'],
            ['verdictAttribute' => 'issues'],
            ['verdictAttribute' => 'motto'],
            ['failedRulesAttribute' => 'verdict'],
            ['verdictAttribute' => 'verdict', 'failedRulesAttribute' => 'verdict'],
            ['contextAttributes' => ['nope']],
            ['passThreshold' => 101],
            ['apiKey' => null],
            ['provider' => 'anthropic', 'baseUrl' => 'https://proxy.example.com'],
            ['provider' => 'openai_compatible', 'apiKey' => null],
            ['language' => 'ja'],
            ['rendition' => 'nope'],
        ] as $invalid) {
            try {
                $integrationManager->validateIntegration($this->createIntegration($invalid));
                $this->fail('Expected an invalid configuration for '.json_encode($invalid));
            } catch (InvalidConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheJobRunsOnAssetIngestWhenIncomingAssetsAreProcessed(): void
    {
        $this->setUpScene();
        $ingest = new Workflow('ingest');
        $ingest->getOn()->offsetSet(AssetIngestWorkflowEvent::EVENT, new OnEvent(AssetIngestWorkflowEvent::EVENT));
        $other = new Workflow('attributes_update');
        $other->getOn()->offsetSet('attributes_update', new OnEvent('attributes_update'));

        $config = self::getService(IntegrationManager::class)->getIntegrationConfiguration($this->createIntegration());
        $integration = $config->getIntegration();
        $this->assertInstanceOf(WorkflowIntegrationInterface::class, $integration);
        $this->assertSame([], iterator_to_array($integration->getWorkflowJobDefinitions($config, $ingest), false), 'processIncoming is off by default');

        $config = self::getService(IntegrationManager::class)->getIntegrationConfiguration($this->createIntegration(['processIncoming' => true]));
        $integration = $config->getIntegration();
        $this->assertInstanceOf(WorkflowIntegrationInterface::class, $integration);
        $jobs = iterator_to_array($integration->getWorkflowJobDefinitions($config, $ingest), false);
        $this->assertCount(1, $jobs);
        $this->assertSame(WorkerQueue::HEAVY_LOW, $jobs[0]->getQueue());
        $this->assertSame(BrandComplianceCheckAction::class.'::evaluateIf', $jobs[0]->getIf());
        $this->assertSame([], iterator_to_array($integration->getWorkflowJobDefinitions($config, $other), false));
    }

    public function testTheAssetIsCheckedAndTheResultWritten(): void
    {
        $this->setUpScene();
        $reference = $this->createAssetWithSource('logo.png', 'image/png', self::createPng(255, 0, 0));
        $integration = $this->createIntegration([
            'referenceAssets' => [['assetId' => $reference->getId(), 'label' => 'Official logo']],
            'scoreAttribute' => 'score',
            'verdictAttribute' => 'verdict',
            'failedRulesAttribute' => 'issues',
        ]);
        $asset = $this->createAssetWithSource('poster.png', 'image/png', self::createPng(0, 0, 255));
        $this->getLlm()->answer([
            'r1' => ['verdict' => 'pass', 'explanation' => 'The logo is intact'],
            'r2' => ['verdict' => 'fail', 'explanation' => 'A green background'],
            'r3' => ['verdict' => 'pass', 'explanation' => 'The mention is there'],
        ]);

        $this->runAction($asset, $integration);

        $requests = $this->getLlm()->getRequests();
        $this->assertCount(1, $requests);
        $request = $requests[0]['request'];
        $this->assertSame('brand_compliance', $request->schemaName);
        $this->assertCount(2, $request->images);
        $this->assertSame('Reference image 1: Official logo', $request->images[0]->label);
        $this->assertSame('Asset to check', $request->images[1]->label);
        $this->assertNotSame($request->images[0]->data, $request->images[1]->data);
        $this->assertStringContainsString(AiBrandComplianceIntegration::DEFAULT_SYSTEM_PROMPT, $request->systemPrompt);
        $this->assertStringContainsString('- r1 (Logo integrity): The logo must be fully visible, never cropped', $request->userText);
        $this->assertStringContainsString('- r3 (Legal mention): The caption ends with the legal mention', $request->userText);
        $this->assertStringContainsString('Our new poster. All rights reserved.', $request->userText, 'The context values are sent');
        $this->assertStringContainsString('<asset_data>', $request->userText);
        $this->assertSame(['r1', 'r2', 'r3'], $request->schema['required']);
        $this->assertFalse($request->schema['additionalProperties']);
        $this->assertSame(ComplianceScorer::RULE_VERDICTS, $request->schema['properties']['r2']['properties']['verdict']['enum']);

        $this->assertSame(['80'], self::values($this->getValues($asset, 'score')));
        $this->assertSame([ComplianceScorer::COMPLIANT], self::values($this->getValues($asset, 'verdict')));
        $issues = $this->getValues($asset, 'issues');
        $this->assertSame(['Colors'], self::values($issues));
        foreach ([...$issues, ...$this->getValues($asset, 'score')] as $value) {
            $this->assertSame(Attribute::ORIGIN_MACHINE, $value->getOrigin());
            $this->assertSame(AiBrandComplianceIntegration::NAME, $value->getOriginVendor());
            $this->assertSame('openai:gpt-test', $value->getOriginVendorContext());
        }

        $report = $this->getReport($integration);
        $this->assertSame(80, $report['score']);
        $this->assertSame(ComplianceScorer::COMPLIANT, $report['verdict']);
        $this->assertSame(AiBrandComplianceIntegration::DEFAULT_PASS_THRESHOLD, $report['threshold']);
        $this->assertSame('openai:gpt-test', $report['model']);
        $this->assertNotFalse(\DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $report['checkedAt']));
        $this->assertSame(['Reference image 1: Official logo'], $report['references']);
        $this->assertSame([
            ['name' => 'Logo integrity', 'weight' => 3, 'blocking' => false, 'verdict' => 'pass', 'explanation' => 'The logo is intact'],
            ['name' => 'Colors', 'weight' => 1, 'blocking' => false, 'verdict' => 'fail', 'explanation' => 'A green background'],
            ['name' => 'Legal mention', 'weight' => 1, 'blocking' => true, 'verdict' => 'pass', 'explanation' => 'The mention is there'],
        ], $report['rules']);
    }

    public function testTheIntegrationOwnsItsAttributes(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration([
            'scoreAttribute' => 'score',
            'verdictAttribute' => 'verdict',
            'failedRulesAttribute' => 'issues',
        ]);
        $asset = $this->createAssetWithSource();
        $this->addValue($asset, 'score', '12', Attribute::ORIGIN_HUMAN);
        $this->addValue($asset, 'verdict', 'compliant', Attribute::ORIGIN_HUMAN);
        $this->addValue($asset, 'issues', 'Old issue', Attribute::ORIGIN_MACHINE, AiBrandComplianceIntegration::NAME);
        $this->getLlm()->answer([
            'r1' => ['verdict' => 'pass', 'explanation' => ''],
            'r2' => ['verdict' => 'pass', 'explanation' => ''],
            'r3' => ['verdict' => 'fail', 'explanation' => 'No legal mention'],
        ]);

        $this->runAction($asset, $integration);

        $this->assertSame(['80'], self::values($this->getValues($asset, 'score')), 'A human value is replaced');
        $this->assertSame([ComplianceScorer::NON_COMPLIANT], self::values($this->getValues($asset, 'verdict')), 'A blocking failure');
        $this->assertSame(['Legal mention'], self::values($this->getValues($asset, 'issues')));

        $this->getLlm()->answer([
            'r1' => ['verdict' => 'pass', 'explanation' => ''],
            'r2' => ['verdict' => 'pass', 'explanation' => ''],
            'r3' => ['verdict' => 'pass', 'explanation' => ''],
        ]);
        $this->runAction($asset, $integration);

        $this->assertSame(['100'], self::values($this->getValues($asset, 'score')));
        $this->assertSame([ComplianceScorer::COMPLIANT], self::values($this->getValues($asset, 'verdict')));
        $this->assertSame([], $this->getValues($asset, 'issues'), 'No failed rule: the attribute is emptied');
    }

    public function testWithoutApplicableRuleTheScoreIsRemoved(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration(['scoreAttribute' => 'score', 'verdictAttribute' => 'verdict']);
        $asset = $this->createAssetWithSource();
        $this->addValue($asset, 'score', '50', Attribute::ORIGIN_MACHINE, AiBrandComplianceIntegration::NAME);
        $this->getLlm()->answer([
            'r1' => ['verdict' => 'not_applicable', 'explanation' => 'No logo'],
            'r2' => ['verdict' => 'not_applicable', 'explanation' => ''],
        ]);

        $this->runAction($asset, $integration);

        $this->assertSame([], $this->getValues($asset, 'score'));
        $this->assertSame([ComplianceScorer::NOT_APPLICABLE], self::values($this->getValues($asset, 'verdict')));
        $report = $this->getReport($integration);
        $this->assertNull($report['score']);
        $this->assertSame(ComplianceScorer::NOT_APPLICABLE, $report['verdict']);
        $this->assertSame(ComplianceScorer::RULE_NOT_APPLICABLE, $report['rules'][2]['verdict'], 'A rule without answer is not applicable');
    }

    public function testTheTermsAreMatchedWithTheEntitiesOfTheList(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration([
            'verdictAttribute' => 'status',
            'failedRulesAttribute' => 'problems',
        ]);
        $asset = $this->createAssetWithSource();
        $this->getLlm()->answer([
            'r1' => ['verdict' => 'fail', 'explanation' => ''],
            'r2' => ['verdict' => 'fail', 'explanation' => ''],
            'r3' => ['verdict' => 'pass', 'explanation' => ''],
        ]);

        $this->runAction($asset, $integration);

        $verdicts = self::getEntityManager()->getRepository(AttributeDefinition::class)->findOneBy(['workspace' => $this->workspace->getId(), 'slug' => 'status'])->getEntityList();
        $nonCompliant = self::getEntityManager()->getRepository(AttributeEntity::class)->findOneBy(['list' => $verdicts->getId(), 'value' => 'non_compliant']);
        $this->assertSame([$nonCompliant->getId()], self::values($this->getValues($asset, 'status')));

        $issues = self::getEntityManager()->getRepository(AttributeDefinition::class)->findOneBy(['workspace' => $this->workspace->getId(), 'slug' => 'problems'])->getEntityList();
        $logo = self::getEntityManager()->getRepository(AttributeEntity::class)->findOneBy(['list' => $issues->getId(), 'value' => 'Logo integrity']);
        $this->assertSame([$logo->getId()], self::values($this->getValues($asset, 'problems')), 'A term out of the list is not written nor created');
        $this->assertSame(1, self::getEntityManager()->getRepository(AttributeEntity::class)->count(['list' => $issues->getId()]));
    }

    public function testADeletedReferenceIsIgnored(): void
    {
        $this->setUpScene();
        $reference = $this->createAssetWithSource('logo.png', 'image/png', self::createPng());
        $integration = $this->createIntegration(['referenceAssets' => [['assetId' => $reference->getId()]]]);
        $reference = self::getEntityManager()->find(Asset::class, $reference->getId());
        $reference->setDeletedAt(new \DateTimeImmutable());
        self::getEntityManager()->flush();
        $asset = $this->createAssetWithSource();
        $this->answerEverything();

        $this->runAction($asset, $integration);

        $request = $this->getLlm()->getRequests()[0]['request'];
        $this->assertSame([], $request->images, 'Neither the deleted reference nor the text asset have an image');
        $this->assertSame([], $this->getReport($integration)['references']);
    }

    public function testARefusalWritesNothing(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration(['scoreAttribute' => 'score']);
        $asset = $this->createAssetWithSource();
        $this->getLlm()->fail(new LlmRefusalException('Declined'));

        $this->runAction($asset, $integration);

        $this->assertSame([], $this->getValues($asset, 'score'));
        $this->assertNull(self::getEntityManager()->getRepository(IntegrationData::class)->findOneBy(['integration' => $integration->getId()]));
    }

    public function testNothingIsSentWithoutImageNorContext(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration(['contextAttributes' => []]);
        $asset = $this->createAssetWithSource();

        $this->runAction($asset, $integration);

        $this->assertSame([], $this->getLlm()->getRequests());
    }

    private function setUpScene(): void
    {
        $this->workspace = $this->getOrCreateDefaultWorkspace(['ownerId' => KeycloakClientTestMock::ADMIN_UID]);
        $this->createDefinition('caption', TextareaAttributeType::NAME);
        $this->createDefinition('motto', KeywordAttributeType::NAME, translatable: true);
        $this->createDefinition('score', NumberAttributeType::NAME);
        $this->createDefinition('verdict', KeywordAttributeType::NAME);
        $this->createDefinition('issues', KeywordAttributeType::NAME, multiple: true);

        $verdicts = $this->createEntityList(['name' => 'Verdicts', 'workspace' => $this->workspace]);
        foreach ([ComplianceScorer::COMPLIANT, ComplianceScorer::NON_COMPLIANT, ComplianceScorer::NOT_APPLICABLE] as $code) {
            $this->createEntity($verdicts, $code, ['translations' => ['en' => ucfirst(str_replace('_', ' ', $code))]]);
        }
        $this->createDefinition('status', EntityAttributeType::NAME, list: $verdicts);
        $issues = $this->createEntityList(['name' => 'Brand issues', 'workspace' => $this->workspace, 'allowNewValues' => true]);
        $this->createEntity($issues, 'Logo integrity');
        $this->createDefinition('problems', EntityAttributeType::NAME, multiple: true, list: $issues);
    }

    private function createDefinition(string $slug, string $type, bool $multiple = false, bool $translatable = false, mixed $list = null): AttributeDefinition
    {
        return $this->createAttributeDefinition([
            'workspace' => $this->workspace,
            'name' => ucfirst($slug),
            'slug' => $slug,
            'type' => $type,
            'multiple' => $multiple,
            'translatable' => $translatable,
            'list' => $list,
        ]);
    }

    private function answerEverything(): void
    {
        $this->getLlm()->answer([
            'r1' => ['verdict' => 'pass', 'explanation' => ''],
            'r2' => ['verdict' => 'pass', 'explanation' => ''],
            'r3' => ['verdict' => 'pass', 'explanation' => ''],
        ]);
    }

    private function getLlm(): FakeLlmClientFactory
    {
        return self::getService(FakeLlmClientFactory::class);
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
        $integration->setName('Brand '.uniqid());
        $integration->setIntegration(AiBrandComplianceIntegration::getName());
        $integration->setConfig(array_merge([
            'provider' => 'openai',
            'apiKey' => 'test-key',
            'model' => 'gpt-test',
            'language' => 'en',
            'rules' => self::RULES,
            'contextAttributes' => ['caption'],
        ], $config));
        $integration->setOwnerId('custom_owner');
        $em->persist($integration);
        $em->flush();

        return $integration;
    }

    private function createAssetWithSource(string $name = 'poster.txt', string $type = 'text/plain', ?string $content = null): Asset
    {
        $em = self::getEntityManager();
        $extension = pathinfo($name, PATHINFO_EXTENSION);
        $path = sprintf('test/%s.%s', uniqid(), $extension);
        $content ??= 'content of '.$name;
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

        $this->addValue($asset, 'caption', 'Our new poster. All rights reserved.', Attribute::ORIGIN_HUMAN);

        return $asset;
    }

    private function addValue(Asset $asset, string $slug, string $value, int $origin, ?string $vendor = null): void
    {
        $em = self::getEntityManager();
        $definition = $em->getRepository(AttributeDefinition::class)->findOneBy(['workspace' => $this->workspace->getId(), 'slug' => $slug]);

        $attribute = new Attribute();
        $attribute->setAsset($em->find(Asset::class, $asset->getId()));
        $attribute->setDefinition($definition);
        $attribute->setValue($value);
        $attribute->setOrigin($origin);
        $attribute->setOriginVendor($vendor);
        $em->persist($attribute);
        $em->flush();
    }

    private static function createPng(int $red = 200, int $green = 80, int $blue = 20): string
    {
        $image = imagecreatetruecolor(32, 24);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, $red, $green, $blue));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function runAction(Asset $asset, WorkspaceIntegration $integration): void
    {
        self::getService(BrandComplianceCheckAction::class)->handle(new RunContext(
            new JobState('workflow-id', 'job-id', JobState::STATUS_RUNNING),
            new NullOutput(),
            new Inputs([
                'assetId' => $asset->getId(),
                'integrationId' => $integration->getId(),
            ]),
            new EnvContainer(),
            new Outputs(),
        ));
    }

    /**
     * @return array<string, mixed>
     */
    private function getReport(WorkspaceIntegration $integration): array
    {
        /** @var IntegrationData|null $data */
        $data = self::getEntityManager()->getRepository(IntegrationData::class)->findOneBy([
            'integration' => $integration->getId(),
            'name' => BrandComplianceChecker::DATA_REPORT,
        ]);
        $this->assertNotNull($data);

        return json_decode((string) $data->getValue(), true);
    }

    /**
     * @return Attribute[]
     */
    private function getValues(Asset $asset, string $slug): array
    {
        $em = self::getEntityManager();
        $em->clear();
        $definition = $em->getRepository(AttributeDefinition::class)->findOneBy(['workspace' => $this->workspace->getId(), 'slug' => $slug]);

        return $em->getRepository(Attribute::class)->findBy([
            'asset' => $asset->getId(),
            'definition' => $definition->getId(),
        ], ['position' => 'ASC']);
    }

    /**
     * @param Attribute[] $attributes
     *
     * @return string[]
     */
    private static function values(array $attributes): array
    {
        return array_map(static fn (Attribute $attribute): string => (string) $attribute->getValue(), $attributes);
    }
}
