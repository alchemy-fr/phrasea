<?php

declare(strict_types=1);

namespace App\Command\PerfDataset;

use App\PerfDataset\AssetPartGenerator;
use App\PerfDataset\DatasetConfig;
use App\PerfDataset\PgImporter;
use App\PerfDataset\Skeleton;
use App\PerfDataset\WorkerPool;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * One unit of work of a parallel generation or import, run in its own process by WorkerPool.
 */
#[AsCommand(name: WorkerPool::WORKER_COMMAND, description: 'Generates or loads one part of a performance dataset', hidden: true)]
final class PerfDatasetWorkerCommand extends Command
{
    public function __construct(
        private readonly PgImporter $importer,
    ) {
        parent::__construct();
    }

    public function __invoke(
        OutputInterface $output,
        #[Argument('"generate" or "load"')]
        string $action,
        #[Argument('The directory of the dump')]
        string $directory,
        #[Argument('The number of the part')]
        int $part,
        #[Option('Load without checking the foreign keys', name: 'replica')]
        bool $replica = false,
    ): int {
        $config = DatasetConfig::read($directory);
        $counts = match ($action) {
            'generate' => new AssetPartGenerator(Skeleton::build($config))->generate($part, $directory),
            'load' => $this->importer->loadFile($directory.'/'.$config->partFile($part), $replica),
            default => throw new \InvalidArgumentException(sprintf('Unknown action "%s"', $action)),
        };

        // The last line of the output is the result read by the pool
        $output->writeln(json_encode(['part' => $part, 'counts' => $counts], JSON_THROW_ON_ERROR));

        return Command::SUCCESS;
    }
}
