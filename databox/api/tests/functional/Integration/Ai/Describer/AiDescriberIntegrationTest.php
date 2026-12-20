<?php

declare(strict_types=1);

namespace App\Tests\Functional\Integration\Ai\Describer;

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
use App\Attribute\Type\DateAttributeType;
use App\Attribute\Type\EntityAttributeType;
use App\Attribute\Type\KeywordAttributeType;
use App\Attribute\Type\NumberAttributeType;
use App\Attribute\Type\TextareaAttributeType;
use App\Consumer\WorkerQueue;
use App\Entity\Core\Asset;
use App\Entity\Core\Attribute;
use App\Entity\Core\AttributeDefinition;
use App\Entity\Core\AttributeEntity;
use App\Entity\Core\EntityList;
use App\Entity\Core\File;
use App\Entity\Core\Workspace;
use App\Entity\Integration\IntegrationData;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\Ai\Describer\AiDescribeAction;
use App\Integration\Ai\Describer\AiDescriberIntegration;
use App\Integration\Ai\Describer\AssetDescriber;
use App\Integration\Ai\Describer\DescriptionWriter;
use App\Integration\Ai\Describer\EntityVocabulary;
use App\Integration\Ai\Llm\LlmException;
use App\Integration\Ai\Llm\LlmRefusalException;
use App\Integration\Core\Similarity\SimilarityIntegration;
use App\Integration\IntegrationManager;
use App\Integration\WorkflowIntegrationInterface;
use App\Service\Workflow\Event\AssetIngestWorkflowEvent;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\Api\Attribute\AttributeApiTestTrait;
use App\Tests\Functional\Integration\Ai\FakeLlmClientFactory;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Console\Output\NullOutput;
use Symfony\Component\RateLimiter\Exception\RateLimitExceededException;

class AiDescriberIntegrationTest extends AbstractDataboxTestCase
{
    use AttributeApiTestTrait;

    private Workspace $workspace;

    public function testConfigurationIsValidated(): void
    {
        $this->setUpScene();
        $integrationManager = self::getService(IntegrationManager::class);

        foreach ([
            [],
            ['provider' => 'anthropic', 'model' => 'claude-opus-5-5'],
            ['provider' => 'ollama', 'apiKey' => null, 'model' => 'llava'],
            ['provider' => 'openai_compatible', 'apiKey' => null, 'baseUrl' => 'http://vllm:8000/v1'],
            ['attributes' => ['description'], 'contextAttributes' => ['content']],
            ['language' => 'fr'],
            ['overwrite' => 'all'],
            ['applyMode' => 'review'],
        ] as $valid) {
            $integrationManager->validateIntegration($this->createIntegration($valid));
            $this->addToAssertionCount(1);
        }

        foreach ([
            ['provider' => 'bedrock'],
            ['model' => ''],
            ['apiKey' => null],
            ['provider' => 'anthropic', 'baseUrl' => 'https://proxy.example.com'],
            ['provider' => 'openai_compatible', 'apiKey' => null],
            ['baseUrl' => 'ftp://example.com/v1'],
            ['attributes' => ['nope']],
            ['contextAttributes' => ['nope']],
            ['language' => 'ja'],
            ['overwrite' => 'never'],
            ['applyMode' => 'later'],
            ['rendition' => 'nope'],
            ['maxTokens' => 10],
        ] as $invalid) {
            try {
                $integrationManager->validateIntegration($this->createIntegration($invalid));
                $this->fail('Expected an invalid configuration for '.json_encode($invalid));
            } catch (InvalidConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testTheExamplesRequireTheSimilarityIntegration(): void
    {
        $this->setUpScene();
        $integrationManager = self::getService(IntegrationManager::class);

        $integrationManager->validateIntegration($this->createIntegration(['examples' => 0, 'exampleScope' => 'workspace']));
        $this->assertInvalidConfiguration($this->createIntegration(['examples' => 3]), 'examples');

        $similarity = new WorkspaceIntegration();
        $similarity->setPublic(true);
        $similarity->setWorkspace($this->workspace);
        $similarity->setIntegration(SimilarityIntegration::NAME);
        $similarity->setConfig(['rendition' => 'thumbnail']);
        $similarity->setEnabled(false);
        $similarity->setOwnerId('custom_owner');
        $em = self::getEntityManager();
        $em->persist($similarity);
        $em->flush();
        $this->assertInvalidConfiguration($this->createIntegration(['examples' => 3]), 'examples', 'A disabled integration finds no example');

        $similarity->setEnabled(true);
        $em->flush();
        foreach ([
            ['examples' => 3],
            ['examples' => 10, 'exampleImages' => 5, 'exampleMinSimilarity' => 0.9, 'exampleScope' => 'workspace'],
        ] as $valid) {
            $integrationManager->validateIntegration($this->createIntegration($valid));
            $this->addToAssertionCount(1);
        }

        foreach ([
            [['examples' => 2, 'exampleImages' => 3], 'exampleImages'],
            [['examples' => 11], null],
            [['examples' => 3, 'exampleImages' => 6], null],
            [['examples' => 3, 'exampleMinSimilarity' => 1.5], null],
            [['examples' => 3, 'exampleScope' => 'everyone'], null],
        ] as [$invalid, $path]) {
            $this->assertInvalidConfiguration($this->createIntegration($invalid), $path);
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
        $this->assertSame(AiDescribeAction::class.'::evaluateIf', $jobs[0]->getIf());
        $this->assertSame([], iterator_to_array($integration->getWorkflowJobDefinitions($config, $other), false));
    }

    public function testTheValuesAreWrittenAsMachineValues(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration();
        $asset = $this->createAssetWithSource();
        $this->getLlm()->answer([
            'description__fr' => 'Un chat sur un canapé',
            'description__en' => 'A cat on a sofa',
            'description__de' => null,
            'date' => '1950-06-01',
            'keywords' => ['cat', 'sofa', 'cat', ''],
            'people' => '2',
        ]);

        $this->runAction($asset, $integration);

        $requests = $this->getLlm()->getRequests();
        $this->assertCount(1, $requests);
        $request = $requests[0]['request'];
        $this->assertSame('openai', $requests[0]['settings']->provider);
        $this->assertSame('gpt-test', $requests[0]['settings']->model);
        $this->assertFalse($request->hasImages());
        $this->assertSame('asset_description', $request->schemaName);
        $this->assertSame(AiDescriberIntegration::DEFAULT_MAX_TOKENS, $request->maxTokens);
        $this->assertStringContainsString(AiDescriberIntegration::DEFAULT_SYSTEM_PROMPT, $request->systemPrompt);
        $this->assertStringContainsString('Annual report of the cat club', $request->userText, 'The context values are sent');
        $this->assertStringContainsString('report.txt', $request->userText);
        $this->assertStringContainsString('<asset_data>', $request->userText);
        $this->assertStringContainsString('Describe the picture in two or three sentences', $request->userText);
        $this->assertSame(
            ['date', 'description__fr', 'description__en', 'description__de', 'keywords', 'people'],
            $request->schema['required'],
        );

        $description = $this->getValues($asset, 'description');
        $this->assertSame(['en' => 'A cat on a sofa', 'fr' => 'Un chat sur un canapé'], self::byLocale($description));
        foreach ($description as $value) {
            $this->assertSame(Attribute::ORIGIN_MACHINE, $value->getOrigin());
            $this->assertSame(AiDescriberIntegration::NAME, $value->getOriginVendor());
            $this->assertSame('openai:gpt-test', $value->getOriginVendorContext());
        }
        $this->assertSame(['1950-06-01T00:00:00+00:00'], self::values($this->getValues($asset, 'date')));
        $this->assertSame(['cat', 'sofa'], self::values($this->getValues($asset, 'keywords')));
        $this->assertSame(['2'], self::values($this->getValues($asset, 'people')));

        $data = self::getEntityManager()->getRepository(IntegrationData::class)->findOneBy([
            'integration' => $integration->getId(),
            'name' => AssetDescriber::DATA_RESULT,
        ]);
        $this->assertNotNull($data);
        $this->assertEquals([
            'description__fr' => 'Un chat sur un canapé',
            'description__en' => 'A cat on a sofa',
            'date' => '1950-06-01',
            'keywords' => ['cat', 'sofa'],
            'people' => 2,
        ], json_decode((string) $data->getValue(), true));
    }

    public function testInvalidValuesAreIgnoredAndTheOthersWritten(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration();
        $asset = $this->createAssetWithSource();
        $this->getLlm()->answer([
            'description__en' => ['not', 'a', 'string'],
            'date' => '1950-13-45',
            'keywords' => ['cat'],
            'people' => 'a few',
        ]);

        $this->runAction($asset, $integration);

        $this->assertSame([], $this->getValues($asset, 'description'));
        $this->assertSame([], $this->getValues($asset, 'date'));
        $this->assertSame([], $this->getValues($asset, 'people'));
        $this->assertSame(['cat'], self::values($this->getValues($asset, 'keywords')));
    }

    public function testTheMachinePolicyKeepsTheOtherValuesAndReplacesItsOwn(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration();
        $asset = $this->createAssetWithSource();
        $this->addValue($asset, 'description', 'Written by a human', 'en', Attribute::ORIGIN_HUMAN);
        $this->addValue($asset, 'description', 'Ancienne description', 'fr', Attribute::ORIGIN_MACHINE, AiDescriberIntegration::NAME);
        $this->addValue($asset, 'keywords', 'label', null, Attribute::ORIGIN_MACHINE, 'aws.rekognition');
        $this->addValue($asset, 'date', '1900-01-01', null, Attribute::ORIGIN_MACHINE, AiDescriberIntegration::NAME);
        $this->answerEverything();

        $this->runAction($asset, $integration);

        $this->assertSame(['en' => 'Written by a human', 'fr' => 'Un chat'], self::byLocale($this->getValues($asset, 'description')));
        $this->assertSame(['label'], self::values($this->getValues($asset, 'keywords')), 'A value of another integration is kept');
        $this->assertSame(['1950-06-01T00:00:00+00:00'], self::values($this->getValues($asset, 'date')));
    }

    public function testTheEmptyPolicyOnlyFillsTheEmptyValues(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration(['overwrite' => DescriptionWriter::OVERWRITE_EMPTY]);
        $asset = $this->createAssetWithSource();
        $this->addValue($asset, 'description', 'Written by a human', 'en', Attribute::ORIGIN_HUMAN);
        $this->addValue($asset, 'date', '1900-01-01', null, Attribute::ORIGIN_MACHINE, AiDescriberIntegration::NAME);
        $this->answerEverything();

        $this->runAction($asset, $integration);

        $this->assertSame(['en' => 'Written by a human', 'fr' => 'Un chat'], self::byLocale($this->getValues($asset, 'description')));
        $this->assertSame(['1900-01-01'], self::values($this->getValues($asset, 'date')));
        $this->assertSame(['cat'], self::values($this->getValues($asset, 'keywords')));
    }

    public function testTheAllPolicyReplacesAnyValue(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration(['overwrite' => DescriptionWriter::OVERWRITE_ALL]);
        $asset = $this->createAssetWithSource();
        $this->addValue($asset, 'description', 'Written by a human', 'en', Attribute::ORIGIN_HUMAN);
        $this->addValue($asset, 'keywords', 'label', null, Attribute::ORIGIN_MACHINE, 'aws.rekognition');
        $this->answerEverything();

        $this->runAction($asset, $integration);

        $description = $this->getValues($asset, 'description');
        $this->assertSame(['en' => 'A cat', 'fr' => 'Un chat'], self::byLocale($description));
        foreach ($description as $value) {
            $this->assertSame(Attribute::ORIGIN_MACHINE, $value->getOrigin());
            $this->assertSame(AiDescriberIntegration::NAME, $value->getOriginVendor());
        }
        $this->assertSame(['cat'], self::values($this->getValues($asset, 'keywords')));
    }

    public function testTheReviewModeIsTheDefault(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration();
        $integration->setConfig(array_diff_key($integration->getConfig(), ['applyMode' => true]));
        self::getEntityManager()->flush();
        $config = self::getService(IntegrationManager::class)->getIntegrationConfiguration($integration);

        $this->assertSame(DescriptionWriter::APPLY_REVIEW, $config['applyMode']);
    }

    public function testTheReviewModeWritesSuggestionsAndLeavesTheValuesUntouched(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration(['applyMode' => DescriptionWriter::APPLY_REVIEW, 'overwrite' => DescriptionWriter::OVERWRITE_ALL]);
        $asset = $this->createAssetWithSource();
        $this->addValue($asset, 'description', 'Ancienne description', 'fr', Attribute::ORIGIN_MACHINE, AiDescriberIntegration::NAME);
        $this->addValue($asset, 'keywords', 'cat', null, Attribute::ORIGIN_HUMAN);
        $this->getLlm()->answer([
            'description__fr' => 'Un chat',
            'description__en' => 'A cat',
            'description__de' => null,
            'date' => '1950-06-01',
            'keywords' => ['Cat', 'sofa'],
            'people' => null,
        ]);

        $this->runAction($asset, $integration);

        $description = $this->getValues($asset, 'description');
        $this->assertSame(['fr' => 'Ancienne description'], self::byLocale(self::withStatus($description, Attribute::STATUS_VALID)), 'The value is only replaced once the suggestion is accepted');
        $this->assertSame(['en' => 'A cat', 'fr' => 'Un chat'], self::byLocale(self::withStatus($description, Attribute::STATUS_REVIEW_PENDING)));
        foreach (self::withStatus($description, Attribute::STATUS_REVIEW_PENDING) as $suggestion) {
            $this->assertSame(Attribute::ORIGIN_MACHINE, $suggestion->getOrigin());
            $this->assertSame(AiDescriberIntegration::NAME, $suggestion->getOriginVendor());
            $this->assertSame('openai:gpt-test', $suggestion->getOriginVendorContext());
        }
        $keywords = $this->getValues($asset, 'keywords');
        $this->assertSame(['cat'], self::values(self::withStatus($keywords, Attribute::STATUS_VALID)));
        $this->assertSame(['sofa'], self::values(self::withStatus($keywords, Attribute::STATUS_REVIEW_PENDING)), 'A value of the asset is not suggested');
        $this->assertSame(['1950-06-01T00:00:00+00:00'], self::values(self::withStatus($this->getValues($asset, 'date'), Attribute::STATUS_REVIEW_PENDING)));

        /** @var IntegrationData $data */
        $data = self::getEntityManager()->getRepository(IntegrationData::class)->findOneBy([
            'integration' => $integration->getId(),
            'name' => AssetDescriber::DATA_RESULT,
        ]);
        $result = json_decode((string) $data->getValue(), true);
        $this->assertSame(DescriptionWriter::APPLY_REVIEW, $result['mode']);
        $this->assertSame(['sofa'], $result['suggestions']['keywords']);
    }

    public function testTheReviewModeReplacesItsSuggestionsAndForgetsTheDeclinedValues(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration(['applyMode' => DescriptionWriter::APPLY_REVIEW]);
        $asset = $this->createAssetWithSource();
        $this->addValue($asset, 'date', '1900-01-01', null, Attribute::ORIGIN_MACHINE, AiDescriberIntegration::NAME, Attribute::STATUS_REVIEW_PENDING);
        $this->addValue($asset, 'keywords', 'dog', null, Attribute::ORIGIN_MACHINE, AiDescriberIntegration::NAME, Attribute::STATUS_REVIEW_PENDING);
        $this->addValue($asset, 'keywords', 'sofa', null, Attribute::ORIGIN_MACHINE, AiDescriberIntegration::NAME, Attribute::STATUS_DECLINED);
        $this->addValue($asset, 'description', 'A  CAT', 'en', Attribute::ORIGIN_MACHINE, AiDescriberIntegration::NAME, Attribute::STATUS_DECLINED);
        $this->getLlm()->answer([
            'description__fr' => null,
            'description__en' => 'A cat',
            'description__de' => null,
            'date' => '1950-06-01',
            'keywords' => ['cat', 'sofa'],
            'people' => null,
        ]);

        $this->runAction($asset, $integration);

        $date = $this->getValues($asset, 'date');
        $this->assertSame(['1950-06-01T00:00:00+00:00'], self::values($date), 'The previous suggestion is replaced');
        $this->assertSame(Attribute::STATUS_REVIEW_PENDING, $date[0]->getStatus());
        $keywords = $this->getValues($asset, 'keywords');
        $this->assertSame(['cat'], self::values(self::withStatus($keywords, Attribute::STATUS_REVIEW_PENDING)));
        $this->assertSame(['sofa'], self::values(self::withStatus($keywords, Attribute::STATUS_DECLINED)), 'A declined value is kept and not suggested again');
        $this->assertSame([], self::withStatus($this->getValues($asset, 'description'), Attribute::STATUS_REVIEW_PENDING));
    }

    public function testTheReviewModeHonoursTheOverwritePolicy(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration(['applyMode' => DescriptionWriter::APPLY_REVIEW]);
        $asset = $this->createAssetWithSource();
        $this->addValue($asset, 'description', 'Written by a human', 'en', Attribute::ORIGIN_HUMAN);
        $this->answerEverything();

        $this->runAction($asset, $integration);

        $description = $this->getValues($asset, 'description');
        $this->assertSame(['en' => 'Written by a human'], self::byLocale(self::withStatus($description, Attribute::STATUS_VALID)));
        $this->assertSame(['fr' => 'Un chat'], self::byLocale(self::withStatus($description, Attribute::STATUS_REVIEW_PENDING)), 'No suggestion over a human value with the "machine" policy');
    }

    public function testTheTermsOfAnEntityListAreMatchedOrCreated(): void
    {
        $this->setUpScene();
        $list = $this->createEntityList(['name' => 'Subjects', 'workspace' => $this->workspace, 'allowNewValues' => true, 'approveNewValues' => false]);
        $animal = $this->createEntity($list, 'Animal', ['translations' => ['fr' => 'Animal'], 'synonyms' => ['en' => ['Pet']]]);
        $this->createAiDefinition('subjects', EntityAttributeType::NAME, 'Subjects of the picture', multiple: true, list: $list);
        $asset = $this->createAssetWithSource();
        $this->getLlm()->answer(['subjects' => ['pet', 'Interior']]);

        $this->runAction($asset, $this->createIntegration(['createEntities' => true]));

        $created = self::getEntityManager()->getRepository(AttributeEntity::class)->findOneBy(['list' => $list->getId(), 'value' => 'Interior']);
        $this->assertNotNull($created);
        $this->assertSame(AttributeEntity::STATUS_PENDING, $created->getStatus());
        $values = self::values($this->getValues($asset, 'subjects'));
        sort($values);
        $expected = [$animal->getId(), $created->getId()];
        sort($expected);
        $this->assertSame($expected, $values);

        $schema = $this->getLlm()->getRequests()[0]['request']->schema;
        $this->assertSame([['type' => 'array', 'items' => ['type' => 'string']], ['type' => 'null']], $schema['properties']['subjects']['anyOf']);
    }

    public function testAnEntityListIsAnEnumWhenNoTermMayBeCreated(): void
    {
        $this->setUpScene();
        $list = $this->createEntityList(['name' => 'Subjects', 'workspace' => $this->workspace, 'allowNewValues' => true]);
        $this->createEntity($list, 'Animal');
        $this->createAiDefinition('subjects', EntityAttributeType::NAME, 'Subjects of the picture', multiple: true, list: $list);
        $asset = $this->createAssetWithSource();
        $this->getLlm()->answer(['subjects' => ['Animal', 'Interior']]);

        $this->runAction($asset, $this->createIntegration());

        $this->assertSame(1, self::getEntityManager()->getRepository(AttributeEntity::class)->count(['list' => $list->getId()]));
        $this->assertCount(1, $this->getValues($asset, 'subjects'));
        $schema = $this->getLlm()->getRequests()[0]['request']->schema;
        $this->assertSame(['type' => 'array', 'items' => ['type' => 'string', 'enum' => ['Animal']]], $schema['properties']['subjects']['anyOf'][0]);
    }

    public function testOnlyTheTermsTheAttributeAcceptsAreOfferedAndWritten(): void
    {
        $this->setUpScene();
        $list = $this->createEntityList(['name' => 'Places', 'workspace' => $this->workspace, 'isHierarchy' => true]);
        $places = $this->createEntity($list, 'Places');
        $provence = $this->createEntity($list, 'Provence', ['parent' => $places]);
        $brittany = $this->createEntity($list, 'Brittany', ['parent' => $places]);
        $empty = $this->createEntity($list, 'None', ['parent' => $places, 'placeholder' => true]);
        $this->createEntity($list, 'Mill', ['parent' => $provence]);
        $mill = $this->createEntity($list, 'Mill', ['parent' => $brittany]);
        $port = $this->createEntity($list, 'Port', ['parent' => $empty]);
        $definition = $this->createAiDefinition('places', EntityAttributeType::NAME, 'Where it was shot', multiple: true, list: $list);
        $definition->setEntityHierarchyDepthMin(1);
        self::getEntityManager()->flush();
        $asset = $this->createAssetWithSource();
        $this->getLlm()->answer(['places' => ['Places > Brittany > Mill', 'Port', 'None', 'Places']]);

        $integration = $this->createIntegration();
        $this->runAction($asset, $integration);

        $values = self::values($this->getValues($asset, 'places'));
        $this->assertEqualsCanonicalizing([$mill->getId(), $port->getId()], $values);
        $request = $this->getLlm()->getRequests()[0]['request'];
        $this->assertEqualsCanonicalizing(
            ['Places > Provence', 'Places > Brittany', 'Places > Provence > Mill', 'Places > Brittany > Mill', 'Places > Port'],
            $request->schema['properties']['places']['anyOf'][0]['items']['enum'],
        );
        $this->assertStringContainsString('do not repeat its ancestors', $request->userText);

        $data = self::getEntityManager()->getRepository(IntegrationData::class)->findOneBy(['integration' => $integration->getId()]);
        $this->assertSame(['places' => ['Mill', 'Port']], json_decode((string) $data?->getValue(), true), 'The users see the labels alone');
    }

    public function testALargeListIsIgnoredByDefault(): void
    {
        $this->setUpScene();
        $this->createLargeList();
        $asset = $this->createAssetWithSource();
        $this->answerEverything();

        $this->runAction($asset, $this->createIntegration());

        $requests = $this->getLlm()->getRequests();
        $this->assertCount(1, $requests);
        $this->assertNotContains('subject', $requests[0]['request']->schema['required']);
    }

    public function testATermOfALargeListIsChosenInASecondCall(): void
    {
        $this->setUpScene();
        $list = $this->createLargeList();
        $asset = $this->createAssetWithSource('photo.png', 'image/png', self::createPng());
        $this->getLlm()->answerInTurn(
            ['date' => '1950-06-01', 'subject' => ['Phares', 'lighthouse keeper']],
            ['subject' => 'Lighthouse'],
        );

        $this->runAction($asset, $this->createIntegration(['largeLists' => true, 'sendImage' => true]));

        $requests = $this->getLlm()->getRequests();
        $this->assertCount(2, $requests);
        $first = $requests[0]['request'];
        $this->assertSame(['type' => 'array', 'items' => ['type' => 'string']], $first->schema['properties']['subject']['anyOf'][0]);
        $this->assertStringContainsString('at most 15 candidate terms', $first->userText);
        $this->assertStringNotContainsString('Term 1', $first->userText);

        $second = $requests[1]['request'];
        $this->assertSame(['subject'], $second->schema['required']);
        $this->assertSame(['type' => 'string', 'enum' => ['Lighthouse']], $second->schema['properties']['subject']['anyOf'][0]);
        $this->assertCount(1, $second->images);
        $this->assertSame($first->images[0]->data, $second->images[0]->data);

        $lighthouse = self::getEntityManager()->getRepository(AttributeEntity::class)->findOneBy(['list' => $list->getId(), 'value' => 'Lighthouse']);
        $this->assertSame([$lighthouse->getId()], self::values($this->getValues($asset, 'subject')));
        $this->assertSame(['1950-06-01T00:00:00+00:00'], self::values($this->getValues($asset, 'date')));
    }

    public function testNoSecondCallIsMadeWithoutLargeListNorCandidate(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration(['largeLists' => true]);
        $this->answerEverything();

        $this->runAction($this->createAssetWithSource(), $integration);
        $this->assertCount(1, $this->getLlm()->getRequests());

        $this->createLargeList();
        $this->runAction($this->createAssetWithSource(), $integration);
        $this->assertCount(2, $this->getLlm()->getRequests(), 'No candidate was answered');
    }

    public function testTheValuesOfTheFirstCallAreWrittenWhenTheSecondOneIsRefused(): void
    {
        $this->setUpScene();
        $this->createLargeList();
        $asset = $this->createAssetWithSource();
        $this->getLlm()->answerInTurn(['date' => '1950-06-01', 'subject' => ['lighthouse']], new LlmRefusalException('Declined'));

        $this->runAction($asset, $this->createIntegration(['largeLists' => true]));

        $this->assertCount(2, $this->getLlm()->getRequests());
        $this->assertSame(['1950-06-01T00:00:00+00:00'], self::values($this->getValues($asset, 'date')));
        $this->assertSame([], $this->getValues($asset, 'subject'));
    }

    public function testTheValuesOfTheFirstCallAreWrittenWhenTheSecondOneFails(): void
    {
        $this->setUpScene();
        $this->createLargeList();
        $asset = $this->createAssetWithSource();
        $integration = $this->createIntegration(['largeLists' => true]);
        $this->getLlm()->answerInTurn(['date' => '1950-06-01', 'subject' => ['lighthouse']], new LlmException('HTTP 503'));

        try {
            $this->runAction($asset, $integration);
            $this->fail('The job should fail');
        } catch (LlmException $e) {
            $this->assertSame('HTTP 503', $e->getMessage());
        }

        $this->assertSame(['1950-06-01T00:00:00+00:00'], self::values($this->getValues($asset, 'date')));
        $this->assertNotNull(self::getEntityManager()->getRepository(IntegrationData::class)->findOneBy(['integration' => $integration->getId()]));
    }

    public function testTheSecondCallIsCountedInTheBudget(): void
    {
        $this->setUpScene();
        $this->createLargeList();
        $asset = $this->createAssetWithSource();
        $integration = $this->createIntegration([
            'largeLists' => true,
            'budgetLimit' => ['enabled' => true, 'limit' => 1, 'policy' => 'fixed_window', 'interval' => '1 day'],
        ]);
        $integration->setOwnerId(KeycloakClientTestMock::ADMIN_UID);
        self::getEntityManager()->flush();
        $this->getLlm()->answerInTurn(['date' => '1950-06-01', 'subject' => ['lighthouse']], ['subject' => 'Lighthouse']);

        try {
            $this->runAction($asset, $integration);
            $this->fail('The budget should be exhausted');
        } catch (RateLimitExceededException) {
            $this->assertCount(1, $this->getLlm()->getRequests());
        }

        $this->assertSame(['1950-06-01T00:00:00+00:00'], self::values($this->getValues($asset, 'date')));
        $this->assertSame([], $this->getValues($asset, 'subject'));
    }

    public function testTheImageIsSent(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration(['sendImage' => true, 'contextAttributes' => []]);
        $asset = $this->createAssetWithSource('photo.png', 'image/png', self::createPng());
        $this->answerEverything();

        $this->runAction($asset, $integration);

        $request = $this->getLlm()->getRequests()[0]['request'];
        $this->assertCount(1, $request->images);
        $this->assertSame('image/png', $request->images[0]->type);
        $this->assertNull($request->images[0]->label);
        $this->assertNotEmpty($this->getValues($asset, 'date'));
    }

    public function testNothingIsSentWithoutImageNorContext(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration(['contextAttributes' => []]);
        $asset = $this->createAssetWithSource();

        $this->runAction($asset, $integration);

        $this->assertSame([], $this->getLlm()->getRequests());
    }

    public function testARefusalWritesNothing(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration();
        $asset = $this->createAssetWithSource();
        $this->getLlm()->fail(new LlmRefusalException('Declined'));

        $this->runAction($asset, $integration);

        $this->assertSame([], $this->getValues($asset, 'date'));
        $this->assertNull(self::getEntityManager()->getRepository(IntegrationData::class)->findOneBy(['integration' => $integration->getId()]));
    }

    public function testAProviderFailureFailsTheJob(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration();
        $asset = $this->createAssetWithSource();
        $this->getLlm()->fail(new LlmException('HTTP 503'));

        $this->expectException(LlmException::class);
        $this->runAction($asset, $integration);
    }

    public function testAssetsWithoutAttributeToDescribeAreSkipped(): void
    {
        $this->setUpScene();
        $integration = $this->createIntegration(['attributes' => ['content']]);

        $context = $this->createMock(JobExecutionContext::class);
        $context->method('getInputs')->willReturn($this->createInputs($this->createAssetWithSource(), $integration));
        $context->expects($this->once())->method('setSkipReason')->with($this->stringContains('No attribute to describe'));

        $this->assertFalse(self::getService(AiDescribeAction::class)->evaluateIf($context));
    }

    private function assertInvalidConfiguration(WorkspaceIntegration $integration, ?string $path, string $message = ''): void
    {
        try {
            self::getService(IntegrationManager::class)->validateIntegration($integration);
            $this->fail('Expected an invalid configuration for '.json_encode($integration->getConfig()).' '.$message);
        } catch (InvalidConfigurationException $e) {
            if (null !== $path) {
                $this->assertSame('root.'.$path, $e->getPath(), $message);
            }
        }
    }

    private function setUpScene(): void
    {
        $this->workspace = $this->getOrCreateDefaultWorkspace(['ownerId' => KeycloakClientTestMock::ADMIN_UID]);
        $this->createAiDefinition('description', TextareaAttributeType::NAME, 'Describe the picture in two or three sentences', translatable: true);
        $this->createAiDefinition('date', DateAttributeType::NAME, 'Try to guess the approximate date of the document');
        $this->createAiDefinition('keywords', KeywordAttributeType::NAME, 'Five keywords', multiple: true);
        $this->createAiDefinition('people', NumberAttributeType::NAME, 'Number of people');
        $this->createAiDefinition('content', TextareaAttributeType::NAME, null);
    }

    private function createAiDefinition(string $slug, string $type, ?string $prompt, bool $multiple = false, bool $translatable = false, mixed $list = null): AttributeDefinition
    {
        $definition = $this->createAttributeDefinition([
            'workspace' => $this->workspace,
            'name' => ucfirst($slug),
            'slug' => $slug,
            'type' => $type,
            'multiple' => $multiple,
            'translatable' => $translatable,
            'list' => $list,
            'no_flush' => true,
        ]);
        $definition->setAiPrompt($prompt);
        self::getEntityManager()->flush();

        return $definition;
    }

    /**
     * A list too large to be offered, with the attribute "subject" bound to it.
     */
    private function createLargeList(): EntityList
    {
        $list = $this->createEntityList(['name' => 'Subjects', 'workspace' => $this->workspace]);
        for ($i = 0; $i < EntityVocabulary::MAX_TERMS; ++$i) {
            $this->createEntity($list, 'Term '.$i, ['no_flush' => true]);
        }
        $this->createEntity($list, 'Lighthouse', ['translations' => ['fr' => 'Phare']]);
        $this->createAiDefinition('subject', EntityAttributeType::NAME, 'Subject of the picture', list: $list);

        return $list;
    }

    private function answerEverything(): void
    {
        $this->getLlm()->answer([
            'description__fr' => 'Un chat',
            'description__en' => 'A cat',
            'description__de' => null,
            'date' => '1950-06-01',
            'keywords' => ['cat'],
            'people' => null,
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
        $integration->setName('AI '.uniqid());
        $integration->setIntegration(AiDescriberIntegration::getName());
        $integration->setConfig(array_merge([
            'provider' => 'openai',
            'apiKey' => 'test-key',
            'model' => 'gpt-test',
            'language' => 'en',
            'sendImage' => false,
            'contextAttributes' => ['content'],
            'applyMode' => DescriptionWriter::APPLY_DIRECT,
        ], $config));
        $integration->setOwnerId('custom_owner');
        $em->persist($integration);
        $em->flush();

        return $integration;
    }

    private function createAssetWithSource(string $name = 'report.txt', string $type = 'text/plain', ?string $content = null): Asset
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

        $this->addValue($asset, 'content', 'Annual report of the cat club', null, Attribute::ORIGIN_MACHINE, 'core.text_extraction');

        return $asset;
    }

    private function addValue(Asset $asset, string $slug, string $value, ?string $locale, int $origin, ?string $vendor = null, int $status = Attribute::STATUS_VALID): void
    {
        $em = self::getEntityManager();
        $definition = $em->getRepository(AttributeDefinition::class)->findOneBy(['workspace' => $this->workspace->getId(), 'slug' => $slug]);

        $attribute = new Attribute();
        $attribute->setAsset($em->find(Asset::class, $asset->getId()));
        $attribute->setDefinition($definition);
        $attribute->setValue($value);
        $attribute->setLocale($locale);
        $attribute->setOrigin($origin);
        $attribute->setOriginVendor($vendor);
        $attribute->setStatus($status);
        $em->persist($attribute);
        $em->flush();
    }

    private static function createPng(): string
    {
        $image = imagecreatetruecolor(32, 24);
        imagefill($image, 0, 0, (int) imagecolorallocate($image, 200, 80, 20));
        ob_start();
        imagepng($image);

        return (string) ob_get_clean();
    }

    private function runAction(Asset $asset, WorkspaceIntegration $integration): void
    {
        self::getService(AiDescribeAction::class)->handle(new RunContext(
            new JobState('workflow-id', 'job-id', JobState::STATUS_RUNNING),
            new NullOutput(),
            $this->createInputs($asset, $integration),
            new EnvContainer(),
            new Outputs(),
        ));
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

    /**
     * @param Attribute[] $attributes
     *
     * @return Attribute[]
     */
    private static function withStatus(array $attributes, int $status): array
    {
        return array_values(array_filter($attributes, static fn (Attribute $attribute): bool => $status === $attribute->getStatus()));
    }

    /**
     * @param Attribute[] $attributes
     *
     * @return array<string, string>
     */
    private static function byLocale(array $attributes): array
    {
        $values = [];
        foreach ($attributes as $attribute) {
            $values[(string) $attribute->getLocale()] = (string) $attribute->getValue();
        }
        ksort($values);

        return $values;
    }
}
