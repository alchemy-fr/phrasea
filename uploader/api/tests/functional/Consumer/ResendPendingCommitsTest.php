<?php

declare(strict_types=1);

namespace App\Tests\Functional\Consumer;

use Alchemy\AuthBundle\Tests\Client\KeycloakClientTestMock;
use Alchemy\MessengerBundle\Transport\TestTransport;
use App\Consumer\Handler\AssetConsumerNotify;
use App\Consumer\Handler\ResendPendingCommits;
use App\Consumer\Handler\ResendPendingCommitsHandler;
use App\Entity\Commit;
use App\Entity\CommitRepository;
use App\Entity\Target;
use App\Repository\TargetRepository;
use App\Tests\Functional\AbstractUploaderTestCase;
use Doctrine\DBAL\Types\Types;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;

/**
 * The commits a target was not notified of are sent once the target may accept them (see TargetListener).
 */
class ResendPendingCommitsTest extends AbstractUploaderTestCase
{
    public function testEnablingATargetAgainResendsItsPendingCommits(): void
    {
        $target = $this->createTarget();
        $id = $target->getId();
        $repository = self::getService(TargetRepository::class);
        for ($i = 0; $i < 3; ++$i) {
            $repository->incrementDeliveryErrorCount($id);
        }
        $this->assertTrue($repository->disableOnDeliveryErrors($id, 3));
        $this->assertFalse($repository->disableOnDeliveryErrors($id, 3), 'Disabled once only');

        $em = self::getEntityManager();
        $em->clear();
        $target = $em->find(Target::class, $id);
        $this->assertFalse($target->isEnabled());
        $this->assertNotNull($target->getDisabledByErrorsAt());

        $queue = $this->intercept();
        $target->setEnabled(true);
        $em->flush();

        $this->assertSame([$id], self::getResentTargetIds($queue));
        $em->clear();
        $target = $em->find(Target::class, $id);
        $this->assertTrue($target->isEnabled());
        $this->assertSame(0, $target->getDeliveryErrorCount());
        $this->assertNull($target->getDisabledByErrorsAt());
    }

    /**
     * The commits refused before the target was disabled would wait forever otherwise.
     */
    public function testChangingTheDeliverySettingsOfAnEnabledTargetResendsItsPendingCommits(): void
    {
        $target = $this->createTarget();
        $em = self::getEntityManager();

        foreach ([
            static fn (Target $target) => $target->setAuthorizationKey('other-key'),
            static fn (Target $target) => $target->setAuthorizationScheme('OAuth'),
            static fn (Target $target) => $target->setTargetUrl('http://localhost/other'),
        ] as $i => $change) {
            $queue = $this->intercept();
            $queue->reset();
            $change($target);
            $em->flush();

            $this->assertSame([$target->getId()], self::getResentTargetIds($queue), 'Change #'.$i);
        }
    }

    public function testSavingATargetWithoutChangingItsDeliverySettingsResendsNothing(): void
    {
        $target = $this->createTarget();
        $em = self::getEntityManager();
        $queue = $this->intercept();

        $target->setName('Renamed');
        $target->setOwnerId(KeycloakClientTestMock::USER_UID);
        $target->setTargetUrl($target->getTargetUrl());
        $target->setAuthorizationKey($target->getAuthorizationKey());
        $target->setEnabled(true);
        $em->flush();
        $this->assertSame([], self::getResentTargetIds($queue));

        // Nothing to send to a target that is disabled, or has no URL
        $target->setEnabled(false);
        $target->setAuthorizationKey('other-key');
        $em->flush();
        $this->assertSame([], self::getResentTargetIds($queue));

        $target->setTargetUrl(null);
        $em->flush();
        $target->setEnabled(true);
        $em->flush();
        $this->assertSame([], self::getResentTargetIds($queue));
    }

    public function testOnlyTheCommitsTheTargetStillHasToBeNotifiedOfAreSent(): void
    {
        $target = $this->createTarget();
        $other = $this->createTarget('Other');
        $em = self::getEntityManager();
        /** @var CommitRepository $repository */
        $repository = $em->getRepository(Commit::class);

        $recent = $this->createCommit($target, '2026-12-03 10:00:00');
        $old = $this->createCommit($target, '2026-12-01 10:00:00');
        $middle = $this->createCommit($target, '2026-12-02 10:00:00');
        $notified = $this->createCommit($target, '2026-12-01 09:00:00');
        $repository->setNotifyDispatchedAt($notified->getId(), new \DateTimeImmutable());
        $acknowledged = $this->createCommit($target, '2026-12-01 08:00:00');
        $acknowledged->setAcknowledged(true);
        $em->flush();
        $this->createCommit($other, '2026-12-01 07:00:00');

        $queue = $this->intercept();
        $handler = self::getService(ResendPendingCommitsHandler::class);
        $handler(new ResendPendingCommits($target->getId()));

        $this->assertSame([$old->getId(), $middle->getId(), $recent->getId()], self::getNotifiedCommitIds($queue), 'The oldest first');
        $em->clear();
        foreach ([$old, $middle, $recent] as $commit) {
            $this->assertNotNull($em->find(Commit::class, $commit->getId())->getNotifyDispatchedAt());
        }

        // Each commit is claimed: a second message sends nothing
        $queue->reset();
        $handler(new ResendPendingCommits($target->getId()));
        $this->assertSame([], self::getNotifiedCommitIds($queue));
    }

    public function testNothingIsSentToATargetThatIsDisabledOrDeleted(): void
    {
        $target = $this->createTarget();
        $this->createCommit($target, '2026-12-01 10:00:00');
        $target->setEnabled(false);
        self::getEntityManager()->flush();

        $queue = $this->intercept();
        $handler = self::getService(ResendPendingCommitsHandler::class);
        $handler(new ResendPendingCommits($target->getId()));
        $handler(new ResendPendingCommits('7c7bf71b-d78e-4fef-ab03-cfd0e7142d09'));

        $this->assertSame([], self::getNotifiedCommitIds($queue));
    }

    private function createTarget(string $name = 'Pushed'): Target
    {
        $target = new Target();
        $target->setName($name);
        $target->setTargetUrl('http://localhost/enqueue');
        $target->setAuthorizationKey('key');
        $em = self::getEntityManager();
        $em->persist($target);
        $em->flush();

        return $target;
    }

    /**
     * A commit its target still has to be notified of.
     */
    private function createCommit(Target $target, string $createdAt): Commit
    {
        $commit = new Commit();
        $commit->setTarget($target);
        $commit->setTotalSize(42);
        $commit->setUserId(KeycloakClientTestMock::ADMIN_UID);
        $commit->setToken('secret_token');
        $em = self::getEntityManager();
        $em->persist($commit);
        $em->flush();

        $em->createQuery(sprintf('UPDATE %s c SET c.createdAt = :createdAt WHERE c.id = :id', Commit::class))
            ->setParameter('createdAt', new \DateTimeImmutable($createdAt), Types::DATETIME_IMMUTABLE)
            ->setParameter('id', $commit->getId())
            ->execute();

        return $commit;
    }

    private function intercept(): InMemoryTransport
    {
        /** @var TestTransport $transport */
        $transport = static::getContainer()->get('messenger.transport.p2');

        return $transport->intercept();
    }

    /**
     * @return string[]
     */
    private static function getResentTargetIds(InMemoryTransport $queue): array
    {
        $ids = [];
        foreach ($queue->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof ResendPendingCommits) {
                $ids[] = $message->getTargetId();
            }
        }
        $queue->reset();

        return $ids;
    }

    /**
     * @return string[]
     */
    private static function getNotifiedCommitIds(InMemoryTransport $queue): array
    {
        $ids = [];
        foreach ($queue->getSent() as $envelope) {
            $message = $envelope->getMessage();
            if ($message instanceof AssetConsumerNotify) {
                $ids[] = $message->getId();
            }
        }

        return $ids;
    }
}
