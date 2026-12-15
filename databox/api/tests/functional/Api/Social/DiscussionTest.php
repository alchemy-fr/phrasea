<?php

declare(strict_types=1);

namespace App\Tests\Functional\Api\Social;

use Alchemy\AclBundle\Model\AccessControlEntryInterface;
use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\CoreBundle\Message\PusherMessage;
use Alchemy\MessengerBundle\Transport\TestTransport;
use ApiPlatform\Test\Client;
use App\Consumer\Handler\Discussion\PostDiscussionMessage;
use App\Entity\Core\Asset;
use App\Entity\Core\Collection;
use App\Entity\Core\DiscussionModeEnum;
use App\Entity\Core\Workspace;
use App\Entity\Core\WorkspaceItemPrivacyInterface;
use App\Entity\Discussion\Message;
use App\Entity\Discussion\Thread;
use App\Realtime\RealtimeChannel;
use App\Security\Voter\DataboxExtraPermissionInterface;
use App\Tests\Functional\AbstractDataboxTestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Discussions on assets: `POST /messages`, `GET|PUT|DELETE /messages/{id}`,
 * `GET /threads/{threadId}/messages` and `GET /threads/{id}`.
 *
 * A thread is keyed by its object (`asset:{id}`) and created by the first
 * message. Reading and posting need to be authenticated and to read the
 * asset; the discussion mode of the workspace may disable the discussions or
 * restrict them to the extra permissions PERM_DISCUSSION_READ / _POST. Only
 * the author, still allowed to post, edits or deletes a message (and the
 * admin, granted everything by the AdminVoter).
 *
 * Setup: USER owns the workspace, OTHER_USER is a member who reads the
 * "public in workspace" asset but not the secret one.
 */
final class DiscussionTest extends AbstractDataboxTestCase
{
    use SocialTestTrait;

    private const string USER = KeycloakClientTestMock::USER_UID;
    private const string OTHER = KeycloakClientTestMock::OTHER_USER_UID;
    private const string ADMIN = KeycloakClientTestMock::ADMIN_UID;
    private const string UNKNOWN_ID = '1a2b3c4d-0000-4000-8000-000000000000';

    private Workspace $workspace;
    private Asset $asset;
    private Asset $secret;

    private function setUpWorkspace(bool $public = false): void
    {
        $this->workspace = $this->createNamedWorkspace(self::USER, 'discussion-ws', $public);
        $this->addUserOnWorkspace(self::OTHER, $this->workspace->getId());

        $this->asset = $this->createAsset([
            'workspace' => $this->workspace,
            'ownerId' => self::USER,
            'public' => $public,
        ]);
        if (!$public) {
            $this->asset->setPrivacy(WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE);
        }
        $this->secret = $this->createAsset([
            'workspace' => $this->workspace,
            'ownerId' => self::USER,
        ]);
        self::getEntityManager()->flush();
    }

    private static function threadKey(Asset $asset): string
    {
        return 'asset:'.$asset->getId();
    }

    /**
     * @param array<string, mixed> $data
     *
     * @return array<string, mixed>
     */
    private function post(Client $client, ?string $userId, array $data): array
    {
        return $client->request('POST', '/messages', self::auth($userId, ['json' => $data]))->toArray(false);
    }

    /**
     * @return array<string, mixed>
     */
    private function postOn(Client $client, string $userId, Asset $asset, string $content): array
    {
        $data = $this->post($client, $userId, [
            'threadKey' => self::threadKey($asset),
            'content' => $content,
        ]);
        $this->assertResponseStatusCodeSame(201);

        return $data;
    }

    private function findThread(Asset $asset): ?Thread
    {
        return self::getEntityManager()->getRepository(Thread::class)->findOneBy(['key' => self::threadKey($asset)]);
    }

    public function testPostRequiresAuthentication(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();

        $this->post($client, null, [
            'threadKey' => self::threadKey($this->asset),
            'content' => 'Hello',
        ]);
        $this->assertResponseStatusCodeSame(403);
        $this->assertNull($this->findThread($this->asset));
    }

    public function testFirstMessageCreatesTheThread(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $this->assertNull($this->findThread($this->asset));

        $data = $this->postOn($client, self::USER, $this->asset, 'First!');

        $this->assertMatchesUuid($data['id']);
        $this->assertSame('First!', $data['content']);
        $this->assertSame(self::USER, $data['author']['id']);
        $this->assertSame('user', $data['author']['username']);
        $this->assertSame('Test User', $data['author']['displayName']);
        $this->assertSame(['edit' => true, 'delete' => true], $data['capabilities']);

        $thread = $this->findThread($this->asset);
        $this->assertNotNull($thread);
        $this->assertSame('/threads/'.$thread->getId(), $data['thread']['@id']);
        $this->assertSame($thread->getId(), $data['thread']['id']);

        // The next message, by key or by id, goes to the same thread
        $this->postOn($client, self::USER, $this->asset, 'Second');
        $this->post($client, self::USER, ['threadId' => $thread->getId(), 'content' => 'Third']);
        $this->assertResponseStatusCodeSame(201);

        self::getEntityManager()->clear();
        $this->assertSame(1, self::getEntityManager()->getRepository(Thread::class)->count([]));
        $this->assertSame(3, self::getEntityManager()->getRepository(Message::class)->count(['thread' => $thread->getId()]));
    }

    public function testReaderMayComment(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();

        $data = $this->postOn($client, self::OTHER, $this->asset, 'I can read it, I can comment it');
        $this->assertSame(self::OTHER, $data['author']['id']);
    }

    public function testCannotDiscussAnInvisibleAsset(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();

        $this->post($client, self::OTHER, [
            'threadKey' => self::threadKey($this->secret),
            'content' => 'Knock knock',
        ]);
        $this->assertResponseStatusCodeSame(403);
        $deniedThread = $this->findThread($this->secret);
        $this->assertNull($deniedThread, 'A denied post does not create the thread');

        // Same through the id of an existing thread
        $this->postOn($client, self::USER, $this->secret, 'Private note');
        $thread = $this->findThread($this->secret);
        $this->assertNotNull($thread);
        $this->post($client, self::OTHER, [
            'threadId' => $thread->getId(),
            'content' => 'Knock knock',
        ]);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testEmptyMessageIsRejected(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();

        $this->post($client, self::USER, [
            'threadKey' => self::threadKey($this->asset),
            'content' => '   ',
        ]);
        $this->assertResponseStatusCodeSame(422);
    }

    public function testMessageWithoutThreadIsRejected(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();

        $this->post($client, self::USER, ['content' => 'Lost']);
        $this->assertResponseStatusCodeSame(422);
    }

    public function testUnknownThreadIdIsRejected(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();

        $this->post($client, self::USER, ['threadId' => self::UNKNOWN_ID, 'content' => 'Hello?']);
        $this->assertResponseStatusCodeSame(400);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function invalidThreadKeyProvider(): iterable
    {
        yield 'no object type' => ['not-a-key'];
        yield 'unknown object' => ['asset:'.self::UNKNOWN_ID];
    }

    #[DataProvider('invalidThreadKeyProvider')]
    public function testInvalidThreadKeyIsRejected(string $threadKey): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();

        $this->post($client, self::USER, ['threadKey' => $threadKey, 'content' => 'Hello?']);
        $this->assertResponseStatusCodeSame(400);
    }

    /**
     * @return iterable<string, array{list<mixed>}>
     */
    public static function invalidAttachmentProvider(): iterable
    {
        yield 'not an object' => [['oops']];
        yield 'without type' => [[['content' => '{}']]];
        yield 'file posted by id' => [[['type' => 'file', 'content' => '{"id": "'.self::UNKNOWN_ID.'"}']]];
    }

    /**
     * @param list<mixed> $attachments
     */
    #[DataProvider('invalidAttachmentProvider')]
    public function testInvalidAttachmentsAreRejected(array $attachments): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();

        $this->post($client, self::USER, [
            'threadKey' => self::threadKey($this->asset),
            'content' => 'See attached',
            'attachments' => $attachments,
        ]);
        $this->assertResponseStatusCodeSame(400);
        self::getEntityManager()->clear();
        $this->assertSame(0, self::getEntityManager()->getRepository(Message::class)->count([]));
    }

    public function testMentionsAreKeptInTheContent(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();

        $content = sprintf('Hey @[other_user](%s), have a look', self::OTHER);
        $data = $this->postOn($client, self::USER, $this->asset, $content);

        $this->assertSame($content, $data['content']);
    }

    public function testPostingDispatchesTheRealtimeAndNotificationMessages(): void
    {
        $client = static::createClient();
        // Keep the kernel (and its intercepting transports) between requests
        $client->disableReboot();
        $this->setUpWorkspace();

        /** @var TestTransport $p1 */
        $p1 = static::getContainer()->get('messenger.transport.p1');
        /** @var TestTransport $p2 */
        $p2 = static::getContainer()->get('messenger.transport.p2');
        $realtime = $p1->intercept();
        $async = $p2->intercept();

        $data = $this->postOn($client, self::USER, $this->asset, 'Notify them');

        $notifications = array_values(array_filter(
            array_map(static fn ($e) => $e->getMessage(), $async->getSent()),
            static fn ($m): bool => $m instanceof PostDiscussionMessage,
        ));
        $this->assertCount(1, $notifications);
        $this->assertSame($data['id'], $notifications[0]->getId());

        $pushes = array_values(array_filter(
            array_map(static fn ($e) => $e->getMessage(), $realtime->getSent()),
            static fn ($m): bool => $m instanceof PusherMessage && str_starts_with($m->getChannel(), RealtimeChannel::THREAD),
        ));
        $this->assertCount(1, $pushes);
        $this->assertSame(RealtimeChannel::thread(self::threadKey($this->asset)), $pushes[0]->getChannel());
        $this->assertSame('message', $pushes[0]->getEvent());
        $this->assertSame(['id' => $data['id']], $pushes[0]->getPayload());
    }

    public function testGetMessageRights(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $id = $this->postOn($client, self::USER, $this->asset, 'Readable')['id'];
        $secretId = $this->postOn($client, self::USER, $this->secret, 'Hidden')['id'];

        $data = $client->request('GET', '/messages/'.$id, self::auth(self::USER))->toArray();
        $this->assertSame('Readable', $data['content']);
        $this->assertSame(['edit' => true, 'delete' => true], $data['capabilities']);

        // A reader sees the message, without edit capabilities
        $data = $client->request('GET', '/messages/'.$id, self::auth(self::OTHER))->toArray();
        $this->assertSame(['edit' => false, 'delete' => false], $data['capabilities']);

        $client->request('GET', '/messages/'.$secretId, self::auth(self::OTHER));
        $this->assertResponseStatusCodeSame(403);

        $client->request('GET', '/messages/'.$id);
        $this->assertResponseStatusCodeSame(401);

        $client->request('GET', '/messages/'.self::UNKNOWN_ID, self::auth(self::USER));
        $this->assertResponseStatusCodeSame(404);
    }

    public function testListThreadMessages(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $this->postOn($client, self::USER, $this->asset, 'one');
        $this->postOn($client, self::OTHER, $this->asset, 'two');
        $this->postOn($client, self::USER, $this->asset, 'three');
        $this->postOn($client, self::USER, $this->secret, 'elsewhere');
        $thread = $this->findThread($this->asset);
        // Timestamps have a one-second precision: spread the messages in time
        foreach (['one' => '-3 minutes', 'two' => '-2 minutes', 'three' => '-1 minute'] as $content => $date) {
            self::getEntityManager()->createQueryBuilder()
                ->update(Message::class, 'm')
                ->set('m.createdAt', ':date')
                ->andWhere('m.content = :content')
                ->setParameter('date', new \DateTimeImmutable($date), 'datetime_immutable')
                ->setParameter('content', $content)
                ->getQuery()
                ->execute();
        }

        $data = $client->request('GET', sprintf('/threads/%s/messages', $thread->getId()), self::auth(self::OTHER))->toArray();
        $this->assertSame(3, $data['totalItems']);
        $this->assertSame(['one', 'two', 'three'], array_column($data['member'], 'content'), 'Oldest first');
        $this->assertSame([self::USER, self::OTHER, self::USER], array_map(static fn (array $m): string => $m['author']['id'], $data['member']));
        $this->assertSame([false, true, false], array_map(static fn (array $m): bool => $m['capabilities']['edit'], $data['member']));
    }

    public function testListMessagesOfAnInvisibleThreadIsDenied(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $this->postOn($client, self::USER, $this->secret, 'Hidden');
        $thread = $this->findThread($this->secret);

        $client->request('GET', sprintf('/threads/%s/messages', $thread->getId()), self::auth(self::OTHER));
        $this->assertResponseStatusCodeSame(403);

        $client->request('GET', sprintf('/threads/%s/messages', $thread->getId()));
        $this->assertResponseStatusCodeSame(401);

        $client->request('GET', sprintf('/threads/%s/messages', self::UNKNOWN_ID), self::auth(self::USER));
        $this->assertResponseStatusCodeSame(404);
    }

    public function testThreadItemIsNotExposed(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $this->postOn($client, self::USER, $this->asset, 'Hello');
        $thread = $this->findThread($this->asset);

        // The route only exists to generate the thread IRI
        $client->request('GET', '/threads/'.$thread->getId(), self::auth(self::USER));
        $this->assertResponseStatusCodeSame(404);
    }

    public function testPublicAssetDiscussionIsNotReadableAnonymously(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace(public: true);
        $id = $this->postOn($client, self::USER, $this->asset, 'Public talk')['id'];
        $thread = $this->findThread($this->asset);

        $client->request('GET', sprintf('/threads/%s/messages', $thread->getId()));
        $this->assertResponseStatusCodeSame(401);

        $client->request('GET', '/messages/'.$id);
        $this->assertResponseStatusCodeSame(401);

        $this->post($client, null, ['threadId' => $thread->getId(), 'content' => 'Anonymous']);
        $this->assertResponseStatusCodeSame(403);

        // The asset itself stays public, without its discussion
        $data = $client->request('GET', self::assetIri($this->asset))->toArray();
        $this->assertFalse($data['capabilities']['readDiscussion']);
        $this->assertFalse($data['capabilities']['postDiscussion']);
        $this->assertArrayNotHasKey('thread', $data);

        $data = $client->request('GET', sprintf('/threads/%s/messages', $thread->getId()), self::auth(self::OTHER))->toArray();
        $this->assertSame(['Public talk'], array_column($data['member'], 'content'));
    }

    public function testOpenDiscussionByDefault(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $this->postOn($client, self::USER, $this->asset, 'Hello');

        $data = $client->request('GET', self::assetIri($this->asset), self::auth(self::OTHER))->toArray();
        $this->assertTrue($data['capabilities']['readDiscussion']);
        $this->assertTrue($data['capabilities']['postDiscussion']);
        $this->assertSame($this->findThread($this->asset)?->getId(), $data['thread']['id']);

        $data = $client->request('GET', '/workspaces/'.$this->workspace->getId(), self::auth(self::USER))->toArray();
        $this->assertSame(DiscussionModeEnum::Open->value, $data['discussionMode']);
    }

    public function testDisabledDiscussionIsKeptUntilEnabledAgain(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $id = $this->postOn($client, self::OTHER, $this->asset, 'Before')['id'];
        $thread = $this->findThread($this->asset);
        $this->setDiscussionMode(DiscussionModeEnum::Disabled);

        foreach ([self::USER, self::OTHER] as $userId) {
            $client->request('GET', sprintf('/threads/%s/messages', $thread->getId()), self::auth($userId));
            $this->assertResponseStatusCodeSame(403);
            $client->request('GET', '/messages/'.$id, self::auth($userId));
            $this->assertResponseStatusCodeSame(403);
            $this->post($client, $userId, ['threadKey' => self::threadKey($this->asset), 'content' => 'During']);
            $this->assertResponseStatusCodeSame(403);
        }
        $client->request('PATCH', '/messages/'.$id, self::patchOptions(self::OTHER, ['json' => ['content' => 'Edited']]));
        $this->assertResponseStatusCodeSame(403);
        $client->request('DELETE', '/messages/'.$id, self::auth(self::OTHER));
        $this->assertResponseStatusCodeSame(403);

        // The admins are granted everything by the API, yet the discussion is hidden from them too
        foreach ([self::USER, self::ADMIN] as $userId) {
            $data = $client->request('GET', self::assetIri($this->asset), self::auth($userId))->toArray();
            $this->assertFalse($data['capabilities']['readDiscussion'], $userId);
            $this->assertFalse($data['capabilities']['postDiscussion'], $userId);
            $this->assertArrayNotHasKey('thread', $data);
        }

        $this->setDiscussionMode(DiscussionModeEnum::Open);
        $data = $client->request('GET', sprintf('/threads/%s/messages', $thread->getId()), self::auth(self::OTHER))->toArray();
        $this->assertSame(['Before'], array_column($data['member'], 'content'));
        $this->postOn($client, self::OTHER, $this->asset, 'After');
    }

    public function testRestrictedDiscussionRequiresThePermissions(): void
    {
        $client = static::createClient();
        // Even on a public asset of a public workspace
        $this->setUpWorkspace(public: true);
        $id = $this->postOn($client, self::USER, $this->asset, 'Before')['id'];
        $thread = $this->findThread($this->asset);
        $this->setDiscussionMode(DiscussionModeEnum::Restricted);

        $client->request('GET', sprintf('/threads/%s/messages', $thread->getId()), self::auth(self::OTHER));
        $this->assertResponseStatusCodeSame(403);
        $client->request('GET', '/messages/'.$id, self::auth(self::OTHER));
        $this->assertResponseStatusCodeSame(403);
        $this->post($client, self::OTHER, ['threadId' => $thread->getId(), 'content' => 'Hi']);
        $this->assertResponseStatusCodeSame(403);
        $this->assertDiscussionCapabilities($client, self::OTHER, read: false, post: false);

        // The owner of the workspace (and of the asset) needs no permission
        $this->postOn($client, self::USER, $this->asset, 'Owner');
        $this->assertDiscussionCapabilities($client, self::USER, read: true, post: true);
    }

    public function testRestrictedDiscussionReadOnly(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $this->postOn($client, self::USER, $this->asset, 'Read me');
        $thread = $this->findThread($this->asset);
        $this->setDiscussionMode(DiscussionModeEnum::Restricted);
        $this->grantDiscussion(Workspace::OBJECT_TYPE, $this->workspace->getId(), [DataboxExtraPermissionInterface::PERM_DISCUSSION_READ]);

        $data = $client->request('GET', sprintf('/threads/%s/messages', $thread->getId()), self::auth(self::OTHER))->toArray();
        $this->assertSame(['Read me'], array_column($data['member'], 'content'));
        $this->post($client, self::OTHER, ['threadId' => $thread->getId(), 'content' => 'Hi']);
        $this->assertResponseStatusCodeSame(403);
        $this->assertDiscussionCapabilities($client, self::OTHER, read: true, post: false);

        // Posting without reading grants nothing
        $this->grantDiscussion(Workspace::OBJECT_TYPE, $this->workspace->getId(), [DataboxExtraPermissionInterface::PERM_DISCUSSION_POST]);
        $this->post($client, self::OTHER, ['threadId' => $thread->getId(), 'content' => 'Hi']);
        $this->assertResponseStatusCodeSame(403);
        $this->assertDiscussionCapabilities($client, self::OTHER, read: false, post: false);
    }

    public function testRestrictedDiscussionReadAndPost(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $this->setDiscussionMode(DiscussionModeEnum::Restricted);
        $this->grantDiscussion(Workspace::OBJECT_TYPE, $this->workspace->getId(), [
            DataboxExtraPermissionInterface::PERM_DISCUSSION_READ,
            DataboxExtraPermissionInterface::PERM_DISCUSSION_POST,
        ]);

        $data = $this->post($client, self::OTHER, [
            'threadKey' => self::threadKey($this->asset),
            'content' => 'With a point',
            'attachments' => [[
                'type' => 'annotation',
                'content' => json_encode(['id' => 'a1', 'type' => 'point'], JSON_THROW_ON_ERROR),
            ]],
        ]);
        $this->assertResponseStatusCodeSame(201);
        $this->assertCount(1, $data['attachments']);
        $this->assertSame(['edit' => true, 'delete' => true], $data['capabilities']);
        $this->assertDiscussionCapabilities($client, self::OTHER, read: true, post: true);
    }

    public function testRestrictedDiscussionGrantedOnTheAsset(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $this->setDiscussionMode(DiscussionModeEnum::Restricted);
        $this->grantDiscussion(Asset::OBJECT_TYPE, $this->asset->getId(), [
            DataboxExtraPermissionInterface::PERM_DISCUSSION_READ,
            DataboxExtraPermissionInterface::PERM_DISCUSSION_POST,
        ]);

        $this->postOn($client, self::OTHER, $this->asset, 'On this asset only');
    }

    public function testRestrictedDiscussionInheritedFromAParentCollection(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $workspace = self::managed($this->workspace);
        $parent = $this->createCollection(['workspace' => $workspace, 'ownerId' => self::USER]);
        $child = $this->createCollection(['workspace' => $workspace, 'ownerId' => self::USER, 'parent' => $parent]);
        $asset = $this->createAsset([
            'workspace' => $workspace,
            'ownerId' => self::USER,
            'collectionId' => $child->getId(),
            'no_flush' => true,
        ]);
        $asset->setPrivacy(WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE);
        self::getEntityManager()->flush();
        $this->setDiscussionMode(DiscussionModeEnum::Restricted);

        $this->post($client, self::OTHER, ['threadKey' => self::threadKey($asset), 'content' => 'Too early']);
        $this->assertResponseStatusCodeSame(403);

        $this->grantDiscussion(Collection::OBJECT_TYPE, $parent->getId(), [
            DataboxExtraPermissionInterface::PERM_DISCUSSION_READ,
            DataboxExtraPermissionInterface::PERM_DISCUSSION_POST,
        ]);
        $this->postOn($client, self::OTHER, $asset, 'Granted by the parent');

        // Not on the other assets of the workspace
        $this->post($client, self::OTHER, ['threadKey' => self::threadKey($this->asset), 'content' => 'Elsewhere']);
        $this->assertResponseStatusCodeSame(403);
    }

    public function testRevokedPermissionDeniesTheMessages(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $this->setDiscussionMode(DiscussionModeEnum::Restricted);
        $this->grantDiscussion(Workspace::OBJECT_TYPE, $this->workspace->getId(), [
            DataboxExtraPermissionInterface::PERM_DISCUSSION_READ,
            DataboxExtraPermissionInterface::PERM_DISCUSSION_POST,
        ]);
        $id = $this->postOn($client, self::OTHER, $this->asset, 'Mine')['id'];

        // Reading only: one's own messages are not editable any more
        $this->grantDiscussion(Workspace::OBJECT_TYPE, $this->workspace->getId(), [DataboxExtraPermissionInterface::PERM_DISCUSSION_READ]);
        $data = $client->request('GET', '/messages/'.$id, self::auth(self::OTHER))->toArray();
        $this->assertSame(['edit' => false, 'delete' => false], $data['capabilities']);
        $client->request('PATCH', '/messages/'.$id, self::patchOptions(self::OTHER, ['json' => ['content' => 'Edited']]));
        $this->assertResponseStatusCodeSame(403);
        $client->request('DELETE', '/messages/'.$id, self::auth(self::OTHER));
        $this->assertResponseStatusCodeSame(403);

        $this->grantDiscussion(Workspace::OBJECT_TYPE, $this->workspace->getId(), []);
        $client->request('GET', '/messages/'.$id, self::auth(self::OTHER));
        $this->assertResponseStatusCodeSame(403);
    }

    public function testDiscussionModeIsAWorkspaceSetting(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $uri = '/workspaces/'.$this->workspace->getId();

        $data = $client->request('PATCH', $uri, self::patchOptions(self::USER, [
            'json' => ['discussionMode' => DiscussionModeEnum::Restricted->value],
        ]))->toArray();
        $this->assertSame(DiscussionModeEnum::Restricted->value, $data['discussionMode']);

        $client->request('PATCH', $uri, self::patchOptions(self::USER, [
            'json' => ['discussionMode' => 'closed'],
        ]));
        $this->assertResponseStatusCodeSame(400);

        $data = $client->request('GET', $uri, self::auth(self::USER))->toArray();
        $this->assertSame(DiscussionModeEnum::Restricted->value, $data['discussionMode']);

        // The default mode is not stored
        $client->request('PATCH', $uri, self::patchOptions(self::USER, [
            'json' => ['discussionMode' => DiscussionModeEnum::Open->value],
        ]));
        $this->assertResponseIsSuccessful();
        self::getEntityManager()->clear();
        $workspace = self::getEntityManager()->find(Workspace::class, $this->workspace->getId());
        $this->assertArrayNotHasKey('discussion', $workspace->getConfig());
    }

    private function setDiscussionMode(DiscussionModeEnum $mode): void
    {
        self::managed($this->workspace)->setDiscussionMode($mode);
        self::getEntityManager()->flush();
    }

    /**
     * Sets the ACE of OTHER on an object: VIEW, with the given extra permissions.
     *
     * @param list<int> $metadata
     */
    private function grantDiscussion(string $objectType, string $objectId, array $metadata): void
    {
        self::getPermissionManager()->updateOrCreateAce(
            AccessControlEntryInterface::TYPE_USER_VALUE,
            self::OTHER,
            $objectType,
            $objectId,
            PermissionInterface::VIEW,
            $metadata,
        );
    }

    private function assertDiscussionCapabilities(Client $client, string $userId, bool $read, bool $post): void
    {
        $data = $client->request('GET', self::assetIri($this->asset), self::auth($userId))->toArray();
        $this->assertSame($read, $data['capabilities']['readDiscussion'], 'readDiscussion');
        $this->assertSame($post, $data['capabilities']['postDiscussion'], 'postDiscussion');
    }

    public function testAuthorEditsAndDeletesOwnMessage(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $id = $this->postOn($client, self::OTHER, $this->asset, 'Typo')['id'];

        $data = $client->request('PATCH', '/messages/'.$id, self::patchOptions(self::OTHER, [
            'json' => ['content' => 'Fixed'],
        ]))->toArray();
        $this->assertResponseIsSuccessful();
        $this->assertSame('Fixed', $data['content']);

        // An empty edit (no content, nothing removed) changes nothing
        $data = $client->request('PATCH', '/messages/'.$id, self::patchOptions(self::OTHER, ['json' => []]))->toArray();
        $this->assertSame('Fixed', $data['content']);

        $client->request('PATCH', '/messages/'.$id, self::patchOptions(self::OTHER, ['json' => ['content' => '']]));
        $this->assertResponseStatusCodeSame(400);

        $client->request('DELETE', '/messages/'.$id, self::auth(self::OTHER));
        $this->assertResponseStatusCodeSame(204);

        $client->request('GET', '/messages/'.$id, self::auth(self::OTHER));
        $this->assertResponseStatusCodeSame(404);
    }

    public function testCannotEditOrDeleteTheMessageOfSomeoneElse(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        // USER owns the workspace and the asset, yet does not own OTHER's words
        $id = $this->postOn($client, self::OTHER, $this->asset, 'Mine')['id'];

        $client->request('PATCH', '/messages/'.$id, self::patchOptions(self::USER, [
            'json' => ['content' => 'Rewritten'],
        ]));
        $this->assertResponseStatusCodeSame(403);

        $client->request('DELETE', '/messages/'.$id, self::auth(self::USER));
        $this->assertResponseStatusCodeSame(403);

        $client->request('PATCH', '/messages/'.$id, self::patchOptions(null, ['json' => ['content' => 'Rewritten']]));
        $this->assertResponseStatusCodeSame(401);

        $data = $client->request('GET', '/messages/'.$id, self::auth(self::USER))->toArray();
        $this->assertSame('Mine', $data['content']);
        $this->assertSame(['edit' => false, 'delete' => false], $data['capabilities']);
    }

    public function testAdminModeratesAnyMessage(): void
    {
        $client = static::createClient();
        $this->setUpWorkspace();
        $id = $this->postOn($client, self::OTHER, $this->asset, 'Spam')['id'];

        $data = $client->request('GET', '/messages/'.$id, self::auth(self::ADMIN))->toArray();
        $this->assertSame(['edit' => true, 'delete' => true], $data['capabilities']);

        $client->request('DELETE', '/messages/'.$id, self::auth(self::ADMIN));
        $this->assertResponseStatusCodeSame(204);
    }
}
