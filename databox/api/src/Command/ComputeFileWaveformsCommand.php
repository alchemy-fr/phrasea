<?php

declare(strict_types=1);

namespace App\Command;

use App\Consumer\Handler\File\ComputeFileWaveform;
use App\Consumer\MessageDeduplication;
use App\Entity\Core\File;
use App\Entity\Core\FileWaveform;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * The rendition jobs compute the waveforms of the audio files they build or pick: this one has
 * them computed for the audio files stored before, or computed again.
 */
#[AsCommand('app:file:compute-waveforms', 'Have the worker compute the waveform of the audio files which have none')]
final class ComputeFileWaveformsCommand extends Command
{
    private const int BATCH_SIZE = 500;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly MessageBusInterface $bus,
    ) {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Option('Compute the waveform of every audio file again, including those which have one')]
        bool $force = false,
    ): int {
        $count = 0;
        $lastId = null;
        do {
            $queryBuilder = $this->em->createQueryBuilder()
                ->select('f.id')
                ->from(File::class, 'f')
                ->andWhere('f.type LIKE :audio')
                ->andWhere('f.importPending = false')
                ->andWhere('f.contentRejected = false')
                ->setParameter('audio', 'audio/%')
                ->orderBy('f.id', 'ASC')
                ->setMaxResults(self::BATCH_SIZE);
            if (!$force) {
                $queryBuilder->andWhere(sprintf('NOT EXISTS (SELECT w.id FROM %s w WHERE w.file = f.id)', FileWaveform::class));
            }
            if (null !== $lastId) {
                $queryBuilder
                    ->andWhere('f.id > :lastId')
                    ->setParameter('lastId', $lastId);
            }

            $ids = array_map(strval(...), $queryBuilder->getQuery()->getSingleColumnResult());
            foreach ($ids as $id) {
                $this->bus->dispatch(MessageDeduplication::coalesce(new ComputeFileWaveform($id, $force)));
            }
            $count += count($ids);
            $lastId = end($ids) ?: null;
        } while (self::BATCH_SIZE === count($ids));

        $io->success(sprintf('%d audio file(s) sent to the worker', $count));

        return Command::SUCCESS;
    }
}
