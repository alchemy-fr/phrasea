<?php

declare(strict_types=1);

namespace App\Api\Processor;

use Alchemy\AuthBundle\Security\Traits\SecurityAwareTrait;
use Alchemy\CoreBundle\Util\DoctrineUtil;
use ApiPlatform\Metadata\Operation;
use ApiPlatform\State\ProcessorInterface;
use App\Api\Model\Input\ThreadMessageInput;
use App\Consumer\Handler\Discussion\PostDiscussionMessage;
use App\Entity\Discussion\Message;
use App\Entity\Discussion\Thread;
use App\Repository\Discussion\ThreadRepository;
use App\Security\Voter\AbstractVoter;
use App\Service\Discussion\DiscussionManager;
use App\Service\Discussion\DiscussionPusher;
use App\Service\Discussion\MessageAttachmentManager;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * @implements ProcessorInterface<ThreadMessageInput, Message>
 */
class PostMessageProcessor implements ProcessorInterface
{
    use SecurityAwareTrait;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface $bus,
        private readonly ThreadRepository $threadRepository,
        private readonly DiscussionPusher $discussionPusher,
        private readonly MessageAttachmentManager $attachmentManager,
        private readonly DiscussionManager $discussionManager,
    ) {
    }

    /**
     * @param ThreadMessageInput $data
     */
    public function process($data, Operation $operation, array $uriVariables = [], array $context = []): Message
    {
        $user = $this->getStrictUser();

        if ($threadId = $data->threadId) {
            $thread = DoctrineUtil::findStrictByRepo($this->threadRepository, $threadId, throw404: true);
        } else {
            $thread = $this->threadRepository->findOneBy([
                'key' => $data->threadKey,
            ]);

            if (null === $thread) {
                $this->assertThreadObjectExists((string) $data->threadKey);

                $thread = new Thread();
                $thread->setKey($data->threadKey);
                $this->em->persist($thread);
            }
        }

        $this->denyAccessUnlessGranted(AbstractVoter::EDIT, $thread);

        $message = new Message();
        $message->setThread($thread);
        $message->setAuthorId($user->getId());
        $message->setContent($data->content ?? '');
        $this->attachmentManager->handleNewAttachments($message, $data->attachments, $user->getUserIdentifier());
        $this->em->persist($message);
        $this->em->flush();

        $this->discussionPusher->dispatchMessageToThread($message);

        $this->bus->dispatch(new PostDiscussionMessage($message->getId()));

        return $message;
    }

    /**
     * The voter of a new thread resolves its object from the key: both must be valid beforehand.
     */
    private function assertThreadObjectExists(string $threadKey): void
    {
        if (!str_contains($threadKey, ':')) {
            throw new BadRequestHttpException(sprintf('Invalid thread key "%s": expected "<objectType>:<objectId>"', $threadKey));
        }

        [$objectKey, $objectId] = explode(':', $threadKey, 2);
        if (null === $this->discussionManager->findObject($objectKey, $objectId)) {
            throw new NotFoundHttpException(sprintf('Object of thread key "%s" not found', $threadKey));
        }
    }
}
