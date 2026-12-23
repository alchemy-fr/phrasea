<?php

declare(strict_types=1);

namespace App\Command;

use App\Entity\TargetDeliveryError;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand('app:target:purge-delivery-errors', 'Delete the delivery errors of the targets older than the retention delay')]
final class PurgeTargetDeliveryErrorsCommand extends Command
{
    private const int BATCH_SIZE = 5000;

    public function __construct(
        private readonly EntityManagerInterface $em,
    ) {
        parent::__construct();
    }

    public function __invoke(
        OutputInterface $output,
        #[Option('Retention delay in days (0 keeps everything)')]
        string $days = '90',
    ): int {
        if (!ctype_digit($days)) {
            $output->writeln(sprintf('<error>Invalid retention delay "%s"</error>', $days));

            return Command::INVALID;
        }

        $days = (int) $days;
        if (0 === $days) {
            $output->writeln('The retention of the delivery errors is unlimited, nothing to purge.');

            return Command::SUCCESS;
        }

        $connection = $this->em->getConnection();
        $table = $this->em->getClassMetadata(TargetDeliveryError::class)->getTableName();
        $before = new \DateTimeImmutable(sprintf('-%d days', $days));

        // By batches: a single DELETE of millions of rows would lock the table for long
        $total = 0;
        do {
            $deleted = (int) $connection->executeStatement(
                sprintf('DELETE FROM %1$s WHERE id IN (SELECT id FROM %1$s WHERE created_at < :before LIMIT :limit)', $table),
                ['before' => $before, 'limit' => self::BATCH_SIZE],
                ['before' => Types::DATETIME_IMMUTABLE, 'limit' => ParameterType::INTEGER],
            );
            $total += $deleted;
        } while ($deleted >= self::BATCH_SIZE);

        $output->writeln(sprintf('%d delivery errors older than %d days deleted.', $total, $days));

        return Command::SUCCESS;
    }
}
