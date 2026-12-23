<?php

declare(strict_types=1);

namespace App\Tests\Functional\Consumer;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\MessengerBundle\Transport\TestTransport;
use Alchemy\NotifierBundle\Message\SendNotification;
use Alchemy\NotifierBundle\NotifierState;
use App\Consumer\Handler\AssetConsumerNotify;
use App\Consumer\Handler\AssetConsumerNotifyHandler;
use App\Consumer\TargetDeliveryException;
use App\Consumer\TargetDeliveryReporter;
use App\Consumer\TargetPrivateOrigins;
use App\Entity\Asset;
use App\Entity\AssetRepository;
use App\Entity\Commit;
use App\Entity\CommitRepository;
use App\Entity\Target;
use App\Entity\TargetDeliveryError;
use App\Storage\CommitManager;
use App\Tests\Functional\AbstractUploaderTestCase;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Contracts\HttpClient\Exception\ClientExceptionInterface;

class AssetConsumerNotifyHandlerTest extends AbstractUploaderTestCase
{
    public function testAssetConsumerNotify(): void
    {
        $accessToken = 'secret_token';
        $uploaderUrl = 'http://localhost:8080';

        $expectedRequests = [
            function ($method, $url, $options): MockResponse {
                $this->assertEquals('http://localhost/api/v1/upload/enqueue/', $url);
                $postBody = json_decode($options['body'], true, 512, JSON_THROW_ON_ERROR);
                $this->assertArrayHasKey('assets', $postBody);
                $this->assertArrayHasKey('commit_id', $postBody);
                $this->assertCount(2, $postBody['assets']);
                $this->assertEquals('a_token', $postBody['token']);
                $this->assertMatchesUuid($postBody['commit_id']);
                $this->assertEquals('http://localhost:8080', $postBody['base_url']);
                $this->assertSame('POST', $method);
                $this->assertSame(60.0, $options['max_duration']);
                $this->assertSame(0, $options['max_redirects']);

                return new MockResponse('{"meta":{"api_version":"1.4.1","request":"POST \/api\/v1\/upload\/enqueue\/","response_time":"2019-06-05T16:28:24+02:00","http_code":200,"error_type":null,"error_message":null,"error_details":null,"charset":"UTF-8"},"response":{"data":{"assets":["4c097077-a26b-4af4-9a5d-b13fd4c77b3d","a134145e-9461-4f0a-8bd8-7025d31a6b8e"],"publisher":"d03fc9f6-3c6b-4428-8d6f-ba07c7c6e856","token":"a_token"}}}', [
                    'response_headers' => [
                        'Content-Type' => 'application/json',
                    ],
                ]);
            },
        ];

        $clientStub = new MockHttpClient($expectedRequests);

        $handler = new AssetConsumerNotifyHandler(
            $clientStub,
            $this->createEntityManager('http://localhost/api/v1/upload/enqueue/', $accessToken),
            $uploaderUrl,
            new TargetPrivateOrigins('http://localhost', null),
            $reporter = $this->createMock(TargetDeliveryReporter::class),
        );
        $reporter->expects($this->once())->method('reportSuccess');
        $reporter->expects($this->never())->method('reportFailure');

        $message = new AssetConsumerNotify('an_ID');
        $handler($message);

        $this->assertSame(1, $clientStub->getRequestsCount());
    }

    /**
     * The commit stored in the same process (sync transport) is in the identity map, its collection of files empty.
     */
    public function testACommitStoredInTheSameProcessListsItsFiles(): void
    {
        $em = self::getEntityManager();

        $target = new Target();
        $target->setName('Notified target');
        $target->setSlug('notified-target');
        $target->setTargetUrl('http://localhost/api/v1/upload/enqueue/');
        $target->setAuthorizationKey('secret_token');
        $em->persist($target);

        $files = [];
        for ($i = 0; $i < 2; ++$i) {
            $asset = new Asset();
            $asset->setTarget($target);
            $asset->setMimeType('image/jpeg');
            $asset->setPath('a/b/c.jpeg');
            $asset->setSize(42);
            $asset->setOriginalName('foo.jpeg');
            $asset->setUserId(KeycloakClientTestMock::ADMIN_UID);
            $em->persist($asset);
            $files[] = $asset->getId();
        }
        $em->flush();

        $commit = new Commit();
        $commit->setTarget($target);
        $commit->setFiles($files);
        $commit->setUserId(KeycloakClientTestMock::ADMIN_UID);
        $this->assertTrue(self::getService(CommitManager::class)->store($commit));

        $sent = null;
        $clientStub = new MockHttpClient(function (string $method, string $url, array $options) use (&$sent): MockResponse {
            $sent = json_decode($options['body'], true, 512, JSON_THROW_ON_ERROR);

            return new MockResponse('{}');
        });

        $handler = new AssetConsumerNotifyHandler(
            $clientStub,
            $em,
            'http://localhost:8080',
            new TargetPrivateOrigins('http://localhost', null),
            self::getService(TargetDeliveryReporter::class),
        );
        $handler(new AssetConsumerNotify($commit->getId()));

        $this->assertSame(1, $clientStub->getRequestsCount());
        $this->assertSame($commit->getId(), $sent['commit_id']);
        $this->assertEqualsCanonicalizing($files, $sent['assets']);
    }

    #[DataProvider('getPrivateTargets')]
    public function testPrivateTargetIsNotNotified(string $targetUrl): void
    {
        $clientStub = new MockHttpClient(fn (): MockResponse => new MockResponse('{}'));

        $handler = new AssetConsumerNotifyHandler(
            $clientStub,
            $this->createEntityManager($targetUrl, 'secret_token'),
            'http://localhost:8080',
            new TargetPrivateOrigins(null, null),
            $reporter = $this->createMock(TargetDeliveryReporter::class),
        );
        // Nothing tells the refusal of the private network from a network failure: retryable
        $reporter->expects($this->once())
            ->method('reportFailure')
            ->with($this->isInstanceOf(Commit::class), $this->isInstanceOf(TransportException::class), 2)
            ->willReturn(true);

        try {
            $handler(new AssetConsumerNotify('an_ID'), 2);
            $this->fail('A target on the private network must not be notified');
        } catch (TargetDeliveryException $e) {
            $this->assertInstanceOf(TransportException::class, $e->getPrevious());
            $this->assertNull($e->statusCode);
        }

        $this->assertSame(0, $clientStub->getRequestsCount());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function getPrivateTargets(): array
    {
        return [
            'Private IP' => ['https://10.0.0.1/enqueue'],
            'Loopback host' => ['http://localhost/api/v1/upload/enqueue/'],
            'IPv4-mapped IPv6 address' => ['http://[::ffff:10.0.0.1]/'],
        ];
    }

    public function testACommitTheTargetRefusesIsRecordedAndItsOwnerTold(): void
    {
        $target = $this->createPushedTarget(KeycloakClientTestMock::USER_UID);
        $commit = $this->createCommit($target);
        $notifications = $this->interceptNotifications();
        $client = new MockHttpClient(new MockResponse('Wrong key "s3cr3t-key"', ['http_code' => 403]));

        // No exception: sending the same request again would be refused as well
        $this->createHandler($client)(new AssetConsumerNotify($commit->getId()));

        $this->assertSame(1, $client->getRequestsCount());

        $em = self::getEntityManager();
        $em->clear();
        $errors = $em->getRepository(TargetDeliveryError::class)->findBy(['target' => $target->getId()]);
        $this->assertCount(1, $errors);
        $error = $errors[0];
        $this->assertSame($commit->getId(), $error->getCommit()?->getId());
        $this->assertSame(403, $error->getStatusCode());
        $this->assertSame('HTTP 403 Forbidden', $error->getMessage());
        $this->assertSame('Wrong key "***"', $error->getResponseBody());
        $this->assertFalse($error->isRetryable());
        $this->assertSame(1, $error->getAttempt());

        $this->assertNull($em->find(Commit::class, $commit->getId())->getNotifyDispatchedAt(), 'The commit is to notify again');
        $target = $em->find(Target::class, $target->getId());
        $this->assertSame(1, $target->getDeliveryErrorCount());
        $this->assertTrue($target->isEnabled());

        $sent = self::getSentNotifications($notifications);
        $this->assertCount(1, $sent);
        [$userIds, $topic, $params] = $sent[0];
        $this->assertSame([KeycloakClientTestMock::USER_UID], $userIds);
        $this->assertSame(TargetDeliveryReporter::TOPIC_REJECTED, $topic);
        $this->assertSame('Pushed', $params['targetName']);
        $this->assertSame($target->getId(), $params['targetId']);
        $this->assertSame('HTTP 403 Forbidden', $params['reason']);
        $this->assertSame(1, $params['errorCount']);
        $this->assertSame(3, $params['maxErrors']);
        $this->assertFalse($params['disabled']);
        $this->assertSame(2, $params['assetCount']);
        $this->assertSame($commit->getCreatedAt()->format(\DateTimeInterface::ATOM), $params['commitDate']);
        // The admin: a disabled target cannot be read through the API
        $this->assertStringStartsWith('http', $params['url']);
        $this->assertStringEndsWith(static::getContainer()->get('router')->generate('easyadmin_target_edit', ['entityId' => $target->getId()]), $params['url']);
        // Neither the URL of the target nor its answer, which may hold a secret
        $this->assertStringNotContainsString('s3cr3t-key', json_encode($params, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('enqueue', json_encode($params, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('Wrong key', json_encode($params, JSON_THROW_ON_ERROR));
    }

    public function testATargetRefusingThreeCommitsInARowIsDisabled(): void
    {
        $target = $this->createPushedTarget(KeycloakClientTestMock::USER_UID);
        $commits = [];
        for ($i = 0; $i < 5; ++$i) {
            $commits[] = $this->createCommit($target);
        }
        $notifications = $this->interceptNotifications();
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 401]));
        $handler = $this->createHandler($client);

        foreach (array_slice($commits, 0, 3) as $commit) {
            $handler(new AssetConsumerNotify($commit->getId()));
        }
        $this->assertSame(3, $client->getRequestsCount());

        $em = self::getEntityManager();
        $em->clear();
        $target = $em->find(Target::class, $target->getId());
        $this->assertFalse($target->isEnabled());
        $this->assertSame(3, $target->getDeliveryErrorCount());
        $this->assertNotNull($target->getDisabledByErrorsAt());

        $sent = self::getSentNotifications($notifications);
        $this->assertSame([false, false, true], array_map(static fn (array $notification): bool => $notification[2]['disabled'], $sent));
        $this->assertSame([1, 2, 3], array_map(static fn (array $notification): int => $notification[2]['errorCount'], $sent));

        // A notification already queued when the target was disabled is not sent: the commit waits
        self::getCommitRepository()->setNotifyDispatchedAt($commits[3]->getId(), new \DateTimeImmutable());
        $handler(new AssetConsumerNotify($commits[3]->getId()));
        $this->assertSame(3, $client->getRequestsCount());
        $em->clear();
        $this->assertNull($em->find(Commit::class, $commits[3]->getId())->getNotifyDispatchedAt());
        $this->assertCount(3, self::getSentNotifications($notifications));
    }

    public function testAnErrorReportedOnceTheTargetIsDisabledIsRecordedWithoutNotification(): void
    {
        $target = $this->createPushedTarget(KeycloakClientTestMock::USER_UID);
        $commits = [];
        for ($i = 0; $i < 4; ++$i) {
            $commits[] = $this->createCommit($target);
        }
        $notifications = $this->interceptNotifications();
        $reporter = self::getService(TargetDeliveryReporter::class);
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 403]));

        // Four workers sent a commit at once: the last answer comes after the target was disabled
        foreach ($commits as $commit) {
            try {
                $client->request('POST', 'http://localhost/enqueue')->getContent();
                $this->fail('The answer must be an error');
            } catch (ClientExceptionInterface $e) {
                $this->assertFalse($reporter->reportFailure($commit, $e));
            }
        }

        $em = self::getEntityManager();
        $em->clear();
        $this->assertCount(4, $em->getRepository(TargetDeliveryError::class)->findBy(['target' => $target->getId()]));
        $this->assertFalse($em->find(Target::class, $target->getId())->isEnabled());

        $sent = self::getSentNotifications($notifications);
        $this->assertCount(3, $sent, 'The notification telling that the target is disabled is the last one');
        $this->assertTrue($sent[2][2]['disabled']);
    }

    public function testACommitTheTargetAcceptsRestartsTheCountOfErrors(): void
    {
        $target = $this->createPushedTarget(KeycloakClientTestMock::USER_UID);
        $this->interceptNotifications();
        $statusCodes = [403, 403, 200, 403];
        $client = new MockHttpClient(static function () use (&$statusCodes): MockResponse {
            return new MockResponse('{}', ['http_code' => array_shift($statusCodes)]);
        });
        $handler = $this->createHandler($client);

        $em = self::getEntityManager();
        $accepted = null;
        for ($i = 0; $i < 4; ++$i) {
            $commit = $this->createCommit($target);
            if (2 === $i) {
                $accepted = $commit->getId();
                // As when a failed notification is played again
                self::getCommitRepository()->setNotifyDispatchedAt($accepted, null);
            }
            $handler(new AssetConsumerNotify($commit->getId()));
        }
        $this->assertSame(4, $client->getRequestsCount());

        $em->clear();
        $target = $em->find(Target::class, $target->getId());
        $this->assertSame(1, $target->getDeliveryErrorCount());
        $this->assertTrue($target->isEnabled());
        $this->assertNull($target->getDisabledByErrorsAt());
        $this->assertNotNull($em->find(Commit::class, $accepted)->getNotifyDispatchedAt(), 'A delivered commit is not to notify again');
    }

    #[DataProvider('getRetryableErrors')]
    public function testARetryableErrorIsRecordedAndFailsTheMessage(MockResponse $response, ?int $statusCode, string $message): void
    {
        $target = $this->createPushedTarget(KeycloakClientTestMock::USER_UID);
        $commit = $this->createCommit($target);
        $notifications = $this->interceptNotifications();
        $client = new MockHttpClient($response);

        try {
            $this->createHandler($client)(new AssetConsumerNotify($commit->getId()), 1);
            $this->fail('A retryable error must fail the message, for the worker to send it again');
        } catch (TargetDeliveryException $e) {
            $this->assertSame($statusCode, $e->statusCode);
            $this->assertNotNull($e->getPrevious());
        }

        $em = self::getEntityManager();
        $em->clear();
        $errors = $em->getRepository(TargetDeliveryError::class)->findBy(['target' => $target->getId()]);
        $this->assertCount(1, $errors);
        $this->assertTrue($errors[0]->isRetryable());
        $this->assertSame($statusCode, $errors[0]->getStatusCode());
        $this->assertStringContainsString($message, $errors[0]->getMessage());
        $this->assertSame(2, $errors[0]->getAttempt());

        $target = $em->find(Target::class, $target->getId());
        $this->assertSame(0, $target->getDeliveryErrorCount());
        $this->assertTrue($target->isEnabled());
        $this->assertNotNull($em->find(Commit::class, $commit->getId())->getNotifyDispatchedAt(), 'The worker still has the commit to send');
        $this->assertSame([], self::getSentNotifications($notifications), 'The owner is told once the worker gives up only');
    }

    /**
     * @return array<string, array{0: MockResponse, 1: int|null, 2: string}>
     */
    public static function getRetryableErrors(): array
    {
        return [
            'unavailable' => [new MockResponse('Maintenance', ['http_code' => 503]), 503, 'HTTP 503 Service Unavailable'],
            'too many requests' => [new MockResponse('', ['http_code' => 429]), 429, 'HTTP 429 Too Many Requests'],
            'network' => [new MockResponse('', ['error' => 'Connection refused']), null, 'Connection refused'],
        ];
    }

    public function testTheOwnerIsToldOnceTheWorkerGivesUp(): void
    {
        $target = $this->createPushedTarget(KeycloakClientTestMock::USER_UID);
        $commit = $this->createCommit($target);
        $acknowledged = $this->createCommit($target);
        $acknowledged->setAcknowledged(true);
        self::getEntityManager()->flush();
        $notifications = $this->interceptNotifications();
        $reporter = self::getService(TargetDeliveryReporter::class);

        $reporter->reportRetriesExhausted($commit->getId(), 503);
        $reporter->reportRetriesExhausted($acknowledged->getId(), 503);
        $reporter->reportRetriesExhausted('7c7bf71b-d78e-4fef-ab03-cfd0e7142d09', null);

        $sent = self::getSentNotifications($notifications);
        $this->assertCount(1, $sent);
        [$userIds, $topic, $params] = $sent[0];
        $this->assertSame([KeycloakClientTestMock::USER_UID], $userIds);
        $this->assertSame(TargetDeliveryReporter::TOPIC_FAILED, $topic);
        $this->assertSame('HTTP 503 Service Unavailable', $params['reason']);
        $this->assertSame($target->getId(), $params['targetId']);
        $this->assertSame(2, $params['assetCount']);

        $em = self::getEntityManager();
        $em->clear();
        $this->assertNull($em->find(Commit::class, $commit->getId())->getNotifyDispatchedAt(), 'Sent again once the target is fixed');
        $this->assertSame(0, $em->find(Target::class, $target->getId())->getDeliveryErrorCount(), 'A retryable error does not count towards disabling the target');
    }

    public function testATargetWithoutOwnerIsDisabledWithoutNotification(): void
    {
        $target = $this->createPushedTarget(null);
        $notifications = $this->interceptNotifications();
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('', ['http_code' => 404]));
        $handler = $this->createHandler($client);

        for ($i = 0; $i < 3; ++$i) {
            $handler(new AssetConsumerNotify($this->createCommit($target)->getId()));
        }

        $em = self::getEntityManager();
        $em->clear();
        $this->assertFalse($em->find(Target::class, $target->getId())->isEnabled());
        $this->assertCount(3, $em->getRepository(TargetDeliveryError::class)->findBy(['target' => $target->getId()]));
        $this->assertSame([], self::getSentNotifications($notifications));
    }

    public function testADisabledTargetIsNotNotified(): void
    {
        $target = $this->createPushedTarget(KeycloakClientTestMock::USER_UID);
        $target->setEnabled(false);
        $commit = $this->createCommit($target);
        $em = self::getEntityManager();
        self::getCommitRepository()->setNotifyDispatchedAt($commit->getId(), new \DateTimeImmutable());
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('{}'));

        $this->createHandler($client)(new AssetConsumerNotify($commit->getId()));

        $this->assertSame(0, $client->getRequestsCount());
        $em->clear();
        $this->assertNull($em->find(Commit::class, $commit->getId())->getNotifyDispatchedAt(), 'The commit waits for the target to be enabled again');
        $this->assertSame([], $em->getRepository(TargetDeliveryError::class)->findAll());
    }

    public function testAnAcknowledgedCommitIsNotSentAgain(): void
    {
        $target = $this->createPushedTarget(KeycloakClientTestMock::USER_UID);
        $commit = $this->createCommit($target);
        $commit->setAcknowledged(true);
        self::getEntityManager()->flush();
        $client = new MockHttpClient(static fn (): MockResponse => new MockResponse('{}'));

        $this->createHandler($client)(new AssetConsumerNotify($commit->getId()));

        $this->assertSame(0, $client->getRequestsCount());
    }

    private function createHandler(MockHttpClient $client): AssetConsumerNotifyHandler
    {
        return new AssetConsumerNotifyHandler(
            $client,
            self::getEntityManager(),
            'http://localhost:8080',
            new TargetPrivateOrigins('http://localhost', null),
            self::getService(TargetDeliveryReporter::class),
        );
    }

    private function createPushedTarget(?string $ownerId): Target
    {
        $target = new Target();
        $target->setName('Pushed');
        $target->setTargetUrl('http://localhost/enqueue');
        $target->setAuthorizationKey('s3cr3t-key');
        $target->setOwnerId($ownerId);
        $em = self::getEntityManager();
        $em->persist($target);
        $em->flush();

        return $target;
    }

    /**
     * A stored commit of two files, its notification dispatched.
     */
    private function createCommit(Target $target): Commit
    {
        $em = self::getEntityManager();

        $files = [];
        for ($i = 0; $i < 2; ++$i) {
            $asset = new Asset();
            $asset->setTarget($target);
            $asset->setMimeType('image/jpeg');
            $asset->setPath('a/b/c.jpeg');
            $asset->setSize(42);
            $asset->setOriginalName('foo.jpeg');
            $asset->setUserId(KeycloakClientTestMock::ADMIN_UID);
            $em->persist($asset);
            $files[] = $asset->getId();
        }
        $em->flush();

        $commit = new Commit();
        $commit->setTarget($target);
        $commit->setFiles($files);
        $commit->setUserId(KeycloakClientTestMock::ADMIN_UID);
        $this->assertTrue(self::getService(CommitManager::class)->store($commit));

        $this->assertTrue(self::getCommitRepository()->claimNotifyDispatch($commit->getId()));

        return $commit;
    }

    private static function getCommitRepository(): CommitRepository
    {
        /** @var CommitRepository $repository */
        $repository = self::getEntityManager()->getRepository(Commit::class);

        return $repository;
    }

    /**
     * Queues the notifications instead of delivering them.
     */
    private function interceptNotifications(): InMemoryTransport
    {
        self::getService(NotifierState::class)->setEnabled(true);
        /** @var TestTransport $transport */
        $transport = static::getContainer()->get('messenger.transport.p3');

        return $transport->intercept();
    }

    /**
     * @return list<array{0: string[], 1: string|null, 2: array<string, mixed>}>
     */
    private static function getSentNotifications(InMemoryTransport $queue): array
    {
        $notifications = [];
        foreach ($queue->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if (!$message instanceof SendNotification) {
                continue;
            }
            foreach ($message->selectors as $selector) {
                $notifications[] = [$selector->userIds, $selector->topic?->topic, $selector->topic->params ?? []];
            }
        }

        return $notifications;
    }

    private function createEntityManager(string $targetUrl, string $accessToken): EntityManagerInterface
    {
        $em = $this->createMock(EntityManagerInterface::class);

        $target = new Target();

        $commit = new Commit();
        $commit->setFormData(['foo' => 'bar']);
        $commit->setUserId('d03fc9f6-3c6b-4428-8d6f-ba07c7c6e856');
        $commit->setTarget($target);

        $commit->setToken('a_token');
        $target->setAuthorizationKey($accessToken);
        $target->setTargetUrl($targetUrl);
        $target->setAuthorizationScheme('OAuth');
        $commit->setTarget($target);

        $em->expects($this->once())
            ->method('find')
            ->willReturn($commit);

        $assetRepository = $this->createMock(AssetRepository::class);
        $assetRepository->method('getCommitAssetIds')
            ->with($commit->getId())
            ->willReturn([(new Asset())->getId(), (new Asset())->getId()]);
        $em->method('getRepository')
            ->with(Asset::class)
            ->willReturn($assetRepository);

        return $em;
    }
}
