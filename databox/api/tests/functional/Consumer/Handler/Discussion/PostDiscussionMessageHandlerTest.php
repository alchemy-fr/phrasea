<?php

declare(strict_types=1);

namespace App\Tests\Functional\Consumer\Handler\Discussion;

use Alchemy\AclBundle\Model\AccessControlEntryInterface;
use Alchemy\AclBundle\Security\PermissionInterface;
use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\NotifierBundle\Manager\SubscriptionManager;
use Alchemy\NotifierBundle\Message\SendNotification;
use Alchemy\NotifierBundle\Model\NotifySelectorDto;
use Alchemy\NotifierBundle\NotifierState;
use App\Consumer\Handler\Discussion\PostDiscussionMessage;
use App\Consumer\Handler\Discussion\PostDiscussionMessageHandler;
use App\Entity\Core\Asset;
use App\Entity\Core\DiscussionModeEnum;
use App\Entity\Core\Workspace;
use App\Entity\Core\WorkspaceItemPrivacyInterface;
use App\Entity\Discussion\Message;
use App\Entity\Discussion\Thread;
use App\Security\Voter\DataboxExtraPermissionInterface;
use App\Tests\Functional\AbstractDataboxTestCase;
use App\Tests\Functional\InterceptedTransports;

/**
 * The notifications of a new message only go to the users who can read the discussion when it is sent.
 *
 * Setup: USER owns the workspace and posts, OTHER_USER is a member who reads the asset.
 */
class PostDiscussionMessageHandlerTest extends AbstractDataboxTestCase
{
    private const string USER = KeycloakClientTestMock::USER_UID;
    private const string OTHER = KeycloakClientTestMock::OTHER_USER_UID;

    private Workspace $workspace;
    private Asset $asset;
    private Thread $thread;

    protected function setUp(): void
    {
        parent::setUp();
        self::bootKernel();
        self::getService(NotifierState::class)->setEnabled(true);

        $this->workspace = $this->createWorkspace(['ownerId' => self::USER]);
        $this->addUserOnWorkspace(self::OTHER, $this->workspace->getId());
        $this->asset = $this->createAsset([
            'workspace' => $this->workspace,
            'ownerId' => self::USER,
            'no_flush' => true,
        ]);
        $this->asset->setPrivacy(WorkspaceItemPrivacyInterface::PUBLIC_IN_WORKSPACE);

        $this->thread = new Thread();
        $this->thread->setKey('asset:'.$this->asset->getId());
        self::getEntityManager()->persist($this->thread);
        self::getEntityManager()->flush();
    }

    public function testAMentionedUserWhoCannotReadTheDiscussionIsNeitherSubscribedNorNotified(): void
    {
        $this->setDiscussionMode(DiscussionModeEnum::Restricted);

        $queue = $this->post(sprintf('Hey @[other_user](%s)', self::OTHER));

        $this->assertSame([], $this->getThreadSubscriptions(self::OTHER));
        $this->assertSame([self::USER], $this->getRecipients($queue));

        // Once allowed to read, the next mention subscribes and notifies
        $this->grantOther([DataboxExtraPermissionInterface::PERM_DISCUSSION_READ]);
        $queue = $this->post(sprintf('Hey again @[other_user](%s)', self::OTHER));

        $this->assertNotSame([], $this->getThreadSubscriptions(self::OTHER));
        $this->assertEqualsCanonicalizing([self::USER, self::OTHER], $this->getRecipients($queue));
    }

    public function testAFollowerWhoLostTheRightToReadIsNotNotifiedAnyMore(): void
    {
        self::getService(SubscriptionManager::class)->subscribe(self::OTHER, new NotifySelectorDto(
            event: Asset::EVENT_NEW_COMMENT,
            objectType: Asset::OBJECT_TYPE,
            objectId: $this->asset->getId(),
        ));

        $queue = $this->post('Open discussion');
        $this->assertContains(self::OTHER, $this->getRecipients($queue));

        $this->setDiscussionMode(DiscussionModeEnum::Restricted);
        $queue = $this->post('Restricted discussion');
        $this->assertSame([self::USER], $this->getRecipients($queue));

        $this->setDiscussionMode(DiscussionModeEnum::Disabled);
        $queue = $this->post('Disabled discussion');
        $this->assertSame([], $this->getRecipients($queue));
    }

    private function post(string $content): InterceptedTransports
    {
        $message = new Message();
        $message->setThread($this->thread);
        $message->setAuthorId(self::USER);
        $message->setContent($content);
        self::getEntityManager()->persist($message);
        self::getEntityManager()->flush();

        $queue = InterceptedTransports::intercept(self::getContainer(), 'p2');
        // Only the notifications of this message
        $queue->reset();
        self::getService(PostDiscussionMessageHandler::class)(new PostDiscussionMessage($message->getId()));

        return $queue;
    }

    private function setDiscussionMode(DiscussionModeEnum $mode): void
    {
        $this->workspace->setDiscussionMode($mode);
        self::getEntityManager()->flush();
    }

    /**
     * @param list<int> $metadata
     */
    private function grantOther(array $metadata): void
    {
        self::getPermissionManager()->updateOrCreateAce(
            AccessControlEntryInterface::TYPE_USER_VALUE,
            self::OTHER,
            Workspace::OBJECT_TYPE,
            $this->workspace->getId(),
            PermissionInterface::VIEW,
            $metadata,
        );
    }

    /**
     * @return array<int, string>
     */
    private function getThreadSubscriptions(string $userId): array
    {
        return self::getService(SubscriptionManager::class)->getSubscribedEvents($userId, 'thread', $this->thread->getId());
    }

    /**
     * @return list<string> the users of the selectors sent (the author is left out by the notifier)
     */
    private function getRecipients(InterceptedTransports $queue): array
    {
        $recipients = [];
        foreach ($queue->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if (!$message instanceof SendNotification) {
                continue;
            }
            foreach ($message->selectors as $selector) {
                // Subscribers are resolved here: none left to the notifier
                $this->assertNull($selector->event);
                $recipients = [...$recipients, ...$selector->userIds];
            }
        }

        return array_values(array_unique($recipients));
    }
}
