<?php

declare(strict_types=1);

namespace App\Tests\Functional\Rendition\Phraseanet;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\TestBundle\Helper\FixturesTrait;
use Alchemy\TestBundle\Helper\TestServicesTrait;
use Alchemy\Workflow\Message\JobConsumer;
use ApiPlatform\Test\ApiTestCase;
use App\Consumer\Handler\Phraseanet\PhraseanetDownloadSubdef;
use App\Controller\Integration\PhraseanetIntegrationController;
use App\Entity\Core\File;
use App\Entity\Core\Workspace;
use App\Entity\Integration\WorkspaceIntegration;
use App\Integration\IntegrationManager;
use App\Integration\Phraseanet\PhraseanetApiClientFactory;
use App\Integration\Phraseanet\PhraseanetRenditionIntegration;
use App\Service\Workflow\Action\AcceptFileAction;
use App\Tests\Functional\FileUploadTrait;
use App\Tests\Functional\WithoutSecretKeyTrait;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpKernel\KernelInterface;

class PhraseanetRenditionEnqueueMethodTest extends ApiTestCase
{
    use FixturesTrait;
    use FileUploadTrait;
    use TestServicesTrait;
    use WithoutSecretKeyTrait;

    protected static ?bool $alwaysBootKernel = true;

    /**
     * @param array<string, mixed> $options
     */
    #[\Override]
    protected static function bootKernel(array $options = []): KernelInterface
    {
        return static::bootKernelWithFixtures($options);
    }

    public function testEnqueueIsTriggered(): void
    {
        self::enableFixtures();
        $apiClient = static::createClient();
        $apiClient->disableReboot();

        $queueName = 'p2';
        $inMemoryTransport = $this->interceptMessengerEvents($queueName);
        $heavyTransport = $this->interceptMessengerEvents('heavy');
        $em = self::getService(EntityManagerInterface::class);
        /** @var PhraseanetApiClientFactoryMock $clientFactory */
        $clientFactory = self::getService(PhraseanetApiClientFactory::class);
        $clientMock = $clientFactory->getMock();
        $mockResponse = new MockResponse('');
        $clientMock->setResponseFactory($mockResponse);

        /** @var Workspace $workspace */
        $workspace = $em->getRepository(Workspace::class)->findOneBy([
            'slug' => 'test-workspace',
        ]);

        $integration = new WorkspaceIntegration();
        $integration->setPublic(true);
        $integration->setWorkspace($workspace);
        $integration->setName('Renditions');
        $integration->setIntegration(PhraseanetRenditionIntegration::getName());
        $integration->setConfig([
            'baseUrl' => 'https://foo.bar',
            'token' => 'baz',
            'collectionId' => 42,
            'method' => PhraseanetRenditionIntegration::METHOD_ENQUEUE,
            'renditions' => [
                'thumbnail',
            ],
            'webhookSecret' => 'webhook-secret',
        ]);
        $integration->setOwnerId('custom_owner');
        $em->persist($integration);

        $em->flush();

        $workspaceIri = $this->findIriBy(Workspace::class, [
            'slug' => 'test-workspace',
        ]);

        $response = $apiClient->request('POST', '/assets', [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
            ],
            'json' => [
                'name' => 'Dummy asset',
                'workspace' => $workspaceIri,
            ],
            'extra' => [
                'files' => [
                    'file' => $this->createUploadedFile(__DIR__.'/../../../fixtures/files/alchemy.png'),
                ],
            ],
        ]);
        $this->assertResponseStatusCodeSame(201);
        $this->assertResponseHeaderSame('content-type', 'application/ld+json');
        $this->assertJsonContains([
            '@type' => 'asset',
            'name' => 'Dummy asset',
        ]);
        $json = json_decode($response->getContent(), true);
        $assetId = $json['id'];

        // The workspace has no Content Check integration: the ingest starts with the Phraseanet job,
        // an uploaded source having nothing to import.
        self::assertCount(0, $heavyTransport->get());

        $sent = $inMemoryTransport->getSent();
        $envelope = end($sent);
        $eventMessage = $envelope->getMessage();
        self::assertInstanceOf(JobConsumer::class, $eventMessage);
        $workflowId = $eventMessage->getWorkflowId();
        self::assertEquals(PhraseanetRenditionIntegration::getName().':'.$integration->getId().':enqueue', $eventMessage->getJobId());
        $this->consumeEvent($envelope, $queueName);

        self::assertEquals('POST', $mockResponse->getRequestMethod());
        $requestOptions = $mockResponse->getRequestOptions();
        self::assertEquals('Authorization: OAuth baz', $requestOptions['headers'][0]);
        self::assertEquals('https://foo.bar/api/v1/upload/enqueue/', $mockResponse->getRequestUrl());
        $phraseanetBodyData = json_decode((string) $requestOptions['body'], true, 512, JSON_THROW_ON_ERROR);
        self::assertArraySubset([
            'assets' => [$assetId],
            'publisher' => KeycloakClientTestMock::ADMIN_UID,
            'commit_id' => $assetId,
        ], $phraseanetBodyData);
        $this->assertMatchesRegularExpression(sprintf(
            '#https://api-databox\.[^/]+/integrations/phraseanet/%s/workflows/%s/$#',
            preg_quote($integration->getId(), '#'),
            $workflowId,
        ), $phraseanetBodyData['base_url']);

        $endpoint = sprintf('/integrations/phraseanet/%s/workflows/%s/assets/%s', $integration->getId(), $workflowId, $assetId);
        // Call from Phraseanet without token
        $apiClient->request('GET', $endpoint);
        $this->assertResponseStatusCodeSame(401);

        // Call from Phraseanet with invalid token
        $apiClient->request('GET', $endpoint, [
            'headers' => [
                'Authorization' => 'AssetToken invalidtoken',
            ],
        ]);
        $this->assertResponseStatusCodeSame(403);
        // Call from Phraseanet with valid token
        $apiClient->request('GET', $endpoint, [
            'headers' => [
                'Authorization' => 'AssetToken '.$phraseanetBodyData['token'],
            ],
        ]);
        $this->assertResponseStatusCodeSame(200);
        $originalName = PhraseanetIntegrationController::ASSET_NAME_PREFIX.$assetId.'_'.$workflowId.'.png';
        $this->assertJsonContains([
            'originalName' => $originalName,
            'formData' => [
                AcceptFileAction::COLLECTION_DESTINATION => 42,
            ],
        ]);

        // Phraseanet creates sub definitions...
        // Then we receive webhook for each generated sub def, on the URL given by the integration
        $webhookUrl = $this->getWebhookUrl($integration);
        self::assertSame(sprintf('/integrations/phraseanet/%s/events?token=webhook-secret', $integration->getId()), $webhookUrl);
        $subdefEvent = static fn (string $permalink): array => [
            'event' => 'record.subdef.created',
            'url' => 'foo.bar',
            'data' => [
                'databox_id' => 1,
                'record_id' => 123456,
                'original_name' => $originalName,
                'permalink' => $permalink,
                'subdef_name' => 'thumbnail',
                'type' => 'image/jpeg',
                'size' => 42,
            ],
        ];
        $thumbnailRemoteUrl = 'https://foo.bar/permalink/123456/thumb.jpg';

        // Call without token
        $apiClient->request('POST', sprintf('/integrations/phraseanet/%s/events', $integration->getId()), [
            'json' => $subdefEvent($thumbnailRemoteUrl),
        ]);
        $this->assertResponseStatusCodeSame(401);
        $this->assertCount(0, $heavyTransport->get());

        // Call with an invalid token
        $apiClient->request('POST', sprintf('/integrations/phraseanet/%s/events?token=invalid', $integration->getId()), [
            'json' => $subdefEvent($thumbnailRemoteUrl),
        ]);
        $this->assertResponseStatusCodeSame(401);
        $this->assertCount(0, $heavyTransport->get());

        // A permalink outside of the Phraseanet host is ignored
        $apiClient->request('POST', $webhookUrl, [
            'json' => $subdefEvent('http://169.254.169.254/latest/meta-data/'),
        ]);
        $this->assertResponseStatusCodeSame(200);
        $this->assertCount(0, $heavyTransport->get());

        // Nor on another port of the Phraseanet host
        $apiClient->request('POST', $webhookUrl, [
            'json' => $subdefEvent('http://foo.bar:6379/permalink/123456/thumb.jpg'),
        ]);
        $this->assertResponseStatusCodeSame(200);
        $this->assertCount(0, $heavyTransport->get());

        // Nor the event of the integration of another workspace, which knows its own secret only
        $otherWorkspace = new Workspace();
        $otherWorkspace->setName('Other workspace');
        $otherWorkspace->setSlug('other-workspace');
        $otherWorkspace->setOwnerId('custom_owner');
        $em->persist($otherWorkspace);
        $otherIntegration = new WorkspaceIntegration();
        $otherIntegration->setPublic(true);
        $otherIntegration->setWorkspace($otherWorkspace);
        $otherIntegration->setName('Renditions');
        $otherIntegration->setIntegration(PhraseanetRenditionIntegration::getName());
        $otherIntegration->setConfig([
            ...$integration->getConfig(),
            'webhookSecret' => 'other-secret',
        ]);
        $otherIntegration->setOwnerId('custom_owner');
        $em->persist($otherIntegration);
        $em->flush();
        $apiClient->request('POST', sprintf('/integrations/phraseanet/%s/events?token=other-secret', $otherIntegration->getId()), [
            'json' => $subdefEvent($thumbnailRemoteUrl),
        ]);
        $this->assertResponseStatusCodeSame(200);
        $this->assertCount(0, $heavyTransport->get());

        $apiClient->request('POST', $webhookUrl, [
            'json' => $subdefEvent($thumbnailRemoteUrl),
        ]);
        $this->assertResponseStatusCodeSame(200);

        $envelope = $heavyTransport->get()[0];
        $eventMessage = $envelope->getMessage();
        self::assertInstanceOf(PhraseanetDownloadSubdef::class, $eventMessage);
        $this->consumeEvent($envelope, 'heavy');

        $em = self::getService(EntityManagerInterface::class);
        $em->clear();

        $response = $apiClient->request('GET', '/assets/'.$assetId, [
            'headers' => [
                'Authorization' => 'Bearer '.KeycloakClientTestMock::getJwtFor(KeycloakClientTestMock::ADMIN_UID),
            ],
        ]);
        $this->assertResponseStatusCodeSame(200);
        $this->assertJsonContains([
            '@type' => 'asset',
            'name' => 'Dummy asset',
            'thumbnail' => [
                'file' => [
                    'url' => $thumbnailRemoteUrl,
                ],
            ],
        ]);
        // Measured by the import of the file, never taken from the event
        $thumbnailFile = $em->find(File::class, $response->toArray()['thumbnail']['file']['id']);
        self::assertInstanceOf(File::class, $thumbnailFile);
        self::assertTrue($thumbnailFile->isImportPending());
        self::assertNull($thumbnailFile->getSize());
        self::assertNull($thumbnailFile->getType());
    }

    public function testWebhookWithoutSecretIsRefused(): void
    {
        self::enableFixtures();
        $apiClient = static::createClient();
        $em = self::getService(EntityManagerInterface::class);

        /** @var Workspace $workspace */
        $workspace = $em->getRepository(Workspace::class)->findOneBy([
            'slug' => 'test-workspace',
        ]);

        $integration = new WorkspaceIntegration();
        $integration->setPublic(true);
        $integration->setWorkspace($workspace);
        $integration->setName('Renditions');
        $integration->setIntegration(PhraseanetRenditionIntegration::getName());
        $integration->setConfig([
            'baseUrl' => 'https://foo.bar',
            'token' => 'baz',
            'collectionId' => 42,
            'method' => PhraseanetRenditionIntegration::METHOD_ENQUEUE,
            'renditions' => [
                'thumbnail',
            ],
        ]);
        $integration->setOwnerId('custom_owner');
        $em->persist($integration);
        $em->flush();

        self::assertSame('Not set', $this->getWebhookUrl($integration));

        foreach (['', '?token=', '?token=invalid'] as $query) {
            $apiClient->request('POST', sprintf('/integrations/phraseanet/%s/events%s', $integration->getId(), $query), [
                'json' => ['event' => 'record.subdef.created', 'data' => []],
            ]);
            $this->assertResponseStatusCodeSame(401);
        }
    }

    /**
     * The API cannot decrypt a secret: a webhook secret referring to one matches no token,
     * neither the secret nor a placeholder.
     */
    public function testWebhookSecretReferringToASecretMatchesNoToken(): void
    {
        self::enableFixtures();
        self::removeSecretKey();
        $apiClient = static::createClient();
        $em = self::getService(EntityManagerInterface::class);

        /** @var Workspace $workspace */
        $workspace = $em->getRepository(Workspace::class)->findOneBy([
            'slug' => 'test-workspace',
        ]);
        self::createWorkspaceSecret($workspace, 'PHRASEANET_WEBHOOK', 'webhook-secret');

        $integration = new WorkspaceIntegration();
        $integration->setPublic(true);
        $integration->setWorkspace($workspace);
        $integration->setName('Renditions');
        $integration->setIntegration(PhraseanetRenditionIntegration::getName());
        $integration->setConfig([
            'baseUrl' => 'https://foo.bar',
            'token' => 'baz',
            'collectionId' => 42,
            'method' => PhraseanetRenditionIntegration::METHOD_ENQUEUE,
            'renditions' => [
                'thumbnail',
            ],
            'webhookSecret' => '${PHRASEANET_WEBHOOK}',
        ]);
        $integration->setOwnerId('custom_owner');
        $em->persist($integration);
        $em->flush();

        self::assertSame(sprintf('/integrations/phraseanet/%s/events?token=${PHRASEANET_WEBHOOK}', $integration->getId()), $this->getWebhookUrl($integration));

        foreach (['***', 'webhook-secret', '${PHRASEANET_WEBHOOK}'] as $token) {
            $apiClient->request('POST', sprintf('/integrations/phraseanet/%s/events', $integration->getId()), [
                'query' => ['token' => $token],
                'json' => ['event' => 'record.subdef.created', 'data' => []],
            ]);
            $this->assertResponseStatusCodeSame(401, $token);
        }
    }

    public function testWebhookSecretIsGeneratedAndNotDuplicated(): void
    {
        $integration = self::getService(PhraseanetRenditionIntegration::class);

        $config = $integration->generateConfigurationDefaults([]);
        self::assertMatchesRegularExpression('#^[0-9a-f]{64}$#', $config['webhookSecret']);
        self::assertSame(['webhookSecret' => 'kept'], $integration->generateConfigurationDefaults(['webhookSecret' => 'kept']));

        $duplicated = $integration->prepareDuplicateConfiguration(['webhookSecret' => $config['webhookSecret']]);
        self::assertMatchesRegularExpression('#^[0-9a-f]{64}$#', $duplicated['webhookSecret']);
        self::assertNotSame($config['webhookSecret'], $duplicated['webhookSecret']);
    }

    /**
     * Path and query of the "Webhook URL" shown in the integration information.
     */
    private function getWebhookUrl(WorkspaceIntegration $workspaceIntegration): string
    {
        $config = self::getService(IntegrationManager::class)->getIntegrationConfiguration($workspaceIntegration);
        $info = self::getService(PhraseanetRenditionIntegration::class)->getConfigurationInfo($config);
        $webhook = array_values(array_filter($info, static fn (array $i): bool => 'Webhook URL' === $i['label']));
        self::assertCount(1, $webhook);
        $url = $webhook[0]['value'];
        if (!str_contains((string) $url, '://')) {
            return $url;
        }

        return parse_url((string) $url, PHP_URL_PATH).'?'.parse_url((string) $url, PHP_URL_QUERY);
    }
}
