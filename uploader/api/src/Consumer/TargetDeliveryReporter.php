<?php

declare(strict_types=1);

namespace App\Consumer;

use Alchemy\NotifierBundle\Manager\NotifierManager;
use App\Entity\Asset;
use App\Entity\AssetRepository;
use App\Entity\Commit;
use App\Entity\CommitRepository;
use App\Entity\Target;
use App\Entity\TargetDeliveryError;
use App\Repository\TargetRepository;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Ramsey\Uuid\Uuid;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\HttpClient\Exception\HttpExceptionInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;

/**
 * Records what became of the commits sent to their target, and tells the owner of the target about the errors.
 *
 * An error is either retryable (the target may accept the same request later: the worker sends it again) or not
 * (the target refuses it, as with a wrong authorization key: sending it again is pointless). A target refusing
 * MAX_CONSECUTIVE_ERRORS commits in a row is disabled; its commits wait until it is enabled again (see TargetListener).
 */
readonly class TargetDeliveryReporter
{
    final public const int MAX_CONSECUTIVE_ERRORS = 3;

    /**
     * The target refused a commit.
     */
    final public const string TOPIC_REJECTED = 'target:delivery_rejected';
    /**
     * The worker gave up sending a commit.
     */
    final public const string TOPIC_FAILED = 'target:delivery_failed';

    private const array RETRYABLE_CLIENT_ERRORS = [
        Response::HTTP_REQUEST_TIMEOUT,
        Response::HTTP_TOO_EARLY,
        Response::HTTP_TOO_MANY_REQUESTS,
    ];

    public function __construct(
        private EntityManagerInterface $em,
        private TargetRepository $targetRepository,
        private NotifierManager $notifier,
        private UrlGeneratorInterface $urlGenerator,
        private LoggerInterface $logger,
        private string $uploaderUrl,
    ) {
    }

    /**
     * A redirection or a client error is the answer of the target to this very request, but for the ones asking to
     * come back later. Anything else may pass next time: a server error, or no answer at all, which includes the
     * refusal to reach the private network, that nothing tells apart from a network failure.
     */
    public static function isRetryable(\Throwable $error): bool
    {
        if (!$error instanceof HttpExceptionInterface) {
            return true;
        }

        $statusCode = $error->getResponse()->getStatusCode();

        return $statusCode < 300 || $statusCode >= 500 || in_array($statusCode, self::RETRYABLE_CLIENT_ERRORS, true);
    }

    /**
     * "HTTP 403 Forbidden": the only part of an answer that is safe to show outside the admin.
     */
    public static function describeStatus(int $statusCode): string
    {
        return trim(sprintf('HTTP %d %s', $statusCode, Response::$statusTexts[$statusCode] ?? ''));
    }

    public function reportSuccess(Commit $commit): void
    {
        $target = $commit->getTarget();

        $this->targetRepository->resetDeliveryErrorCount($target->getId());
        if (0 !== $target->getDeliveryErrorCount()) {
            $this->em->refresh($target);
        }

        // A notification played again after its failure left the commit to notify
        $this->getCommitRepository()->markNotified($commit->getId());
    }

    /**
     * @param int $retryCount how many times the worker already sent the commit again
     *
     * @return bool whether the error is retryable
     */
    public function reportFailure(Commit $commit, HttpExceptionInterface|TransportExceptionInterface $error, int $retryCount = 0): bool
    {
        $target = $commit->getTarget();
        $retryable = self::isRetryable($error);
        $statusCode = null;
        $responseBody = null;
        $description = $error->getMessage();

        if ($error instanceof HttpExceptionInterface) {
            $statusCode = $error->getResponse()->getStatusCode();
            $description = self::describeStatus($statusCode);
            try {
                $responseBody = $error->getResponse()->getContent(false);
            } catch (\Throwable) {
                // The status alone tells the error
            }
        }

        $this->em->persist(new TargetDeliveryError(
            $target,
            $commit,
            $statusCode,
            self::removeSecret($description, $target),
            null !== $responseBody ? self::removeSecret($responseBody, $target) : null,
            $retryable,
            $retryCount + 1,
        ));
        $this->em->flush();

        $this->logger->warning(sprintf('Target "%s" could not be notified of commit "%s": %s', $target->getId(), $commit->getId(), $description), [
            'retryable' => $retryable,
            'attempt' => $retryCount + 1,
        ]);

        if ($retryable) {
            return true;
        }

        $this->getCommitRepository()->setNotifyDispatchedAt($commit->getId(), null);

        $this->targetRepository->incrementDeliveryErrorCount($target->getId());
        $disabled = $this->targetRepository->disableOnDeliveryErrors($target->getId(), self::MAX_CONSECUTIVE_ERRORS);
        $this->em->refresh($target);

        if ($disabled) {
            $this->logger->warning(sprintf('Target "%s" disabled: it refused %d commits in a row', $target->getId(), self::MAX_CONSECUTIVE_ERRORS));
        }

        // Once the target is disabled, the notification telling so stays the last one
        if ($disabled || $target->isEnabled()) {
            $this->notifyOwner($commit, self::TOPIC_REJECTED, [
                'reason' => null !== $statusCode ? self::describeStatus($statusCode) : null,
                'errorCount' => min($target->getDeliveryErrorCount(), self::MAX_CONSECUTIVE_ERRORS),
                'maxErrors' => self::MAX_CONSECUTIVE_ERRORS,
                'disabled' => $disabled,
            ]);
        }

        return false;
    }

    /**
     * The worker gave up sending the commit after a retryable error: the commit is to notify again, which enabling
     * the target or changing its URL or authorization does.
     */
    public function reportRetriesExhausted(string $commitId, ?int $statusCode): void
    {
        $commit = $this->em->find(Commit::class, $commitId);
        if (!$commit instanceof Commit || $commit->isAcknowledged()) {
            return;
        }

        $this->getCommitRepository()->setNotifyDispatchedAt($commitId, null);

        $this->notifyOwner($commit, self::TOPIC_FAILED, [
            'reason' => null !== $statusCode ? self::describeStatus($statusCode) : null,
        ]);
    }

    /**
     * Neither the URL of the target nor the body of its answer go in a notification: both may hold a secret.
     *
     * @param array<string, mixed> $params
     */
    private function notifyOwner(Commit $commit, string $topic, array $params): void
    {
        $target = $commit->getTarget();
        $ownerId = $target->getOwnerId();
        // The notifier keys its subscribers by user UUID: any other owner cannot be notified
        if (null === $ownerId || !Uuid::isValid($ownerId)) {
            return;
        }

        /** @var AssetRepository $assetRepository */
        $assetRepository = $this->em->getRepository(Asset::class);

        $this->notifier->notifyUser($ownerId, $topic, $params + [
            'targetId' => $target->getId(),
            'targetName' => (string) $target,
            'commitId' => $commit->getId(),
            'commitDate' => $commit->getCreatedAt()->format(\DateTimeInterface::ATOM),
            'assetCount' => count($assetRepository->getCommitAssetIds($commit->getId())),
            // A disabled target cannot be read through the API: the admin is the only place to fix it
            'url' => rtrim($this->uploaderUrl, '/').$this->urlGenerator->generate('easyadmin_target_edit', ['entityId' => $target->getId()]),
        ]);
    }

    private static function removeSecret(string $text, Target $target): string
    {
        $key = $target->getAuthorizationKey();

        return null !== $key && '' !== $key ? str_replace($key, '***', $text) : $text;
    }

    private function getCommitRepository(): CommitRepository
    {
        /** @var CommitRepository $repository */
        $repository = $this->em->getRepository(Commit::class);

        return $repository;
    }
}
