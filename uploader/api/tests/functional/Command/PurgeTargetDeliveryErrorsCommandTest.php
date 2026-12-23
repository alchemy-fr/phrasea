<?php

declare(strict_types=1);

namespace App\Tests\Functional\Command;

use App\Entity\Target;
use App\Entity\TargetDeliveryError;
use App\Tests\Functional\AbstractUploaderTestCase;
use Doctrine\DBAL\Types\Types;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class PurgeTargetDeliveryErrorsCommandTest extends AbstractUploaderTestCase
{
    public function testOnlyTheErrorsOlderThanTheRetentionDelayAreDeleted(): void
    {
        $em = self::getEntityManager();
        $target = new Target();
        $target->setName('Pushed');
        $target->setTargetUrl('http://localhost/enqueue');
        $em->persist($target);

        $ids = [];
        foreach (['recent' => '-1 day', 'kept' => '-89 days', 'old' => '-91 days', 'older' => '-400 days'] as $name => $age) {
            $error = new TargetDeliveryError($target, null, 403, 'HTTP 403 Forbidden', null, false, 1);
            $em->persist($error);
            $em->flush();
            $em->createQuery(sprintf('UPDATE %s e SET e.createdAt = :createdAt WHERE e.id = :id', TargetDeliveryError::class))
                ->setParameter('createdAt', new \DateTimeImmutable($age), Types::DATETIME_IMMUTABLE)
                ->setParameter('id', $error->getId())
                ->execute();
            $ids[$name] = $error->getId();
        }
        $em->clear();

        $tester = $this->createTester();
        $this->assertSame(Command::INVALID, $tester->execute(['--days' => '-1']));
        $this->assertSame(Command::INVALID, $tester->execute(['--days' => 'abc']));
        $this->assertSame(Command::SUCCESS, $tester->execute(['--days' => '0']));
        $this->assertCount(4, $em->getRepository(TargetDeliveryError::class)->findAll());

        $this->assertSame(Command::SUCCESS, $tester->execute([]));
        $this->assertStringContainsString('2 delivery errors older than 90 days deleted', $tester->getDisplay());
        $this->assertSame(
            [$ids['recent'], $ids['kept']],
            array_map(static fn (TargetDeliveryError $error): string => $error->getId(), $em->getRepository(TargetDeliveryError::class)->findBy([], ['createdAt' => 'DESC'])),
        );

        $em->clear();
        $this->assertSame(Command::SUCCESS, $tester->execute(['--days' => '30']));
        $this->assertSame(
            [$ids['recent']],
            array_map(static fn (TargetDeliveryError $error): string => $error->getId(), $em->getRepository(TargetDeliveryError::class)->findAll()),
        );
    }

    private function createTester(): CommandTester
    {
        return new CommandTester(new Application(self::$kernel)->find('app:target:purge-delivery-errors'));
    }
}
