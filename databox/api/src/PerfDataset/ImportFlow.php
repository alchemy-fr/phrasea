<?php

declare(strict_types=1);

namespace App\PerfDataset;

use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;

/**
 * The interactive import of a dump: confirmation, load, then the offer to index the assets.
 */
final readonly class ImportFlow
{
    /**
     * Above this number of assets, an import drops the secondary indexes while it loads.
     */
    public const int FAST_THRESHOLD = 2_000_000;

    public function __construct(
        private PgImporter $importer,
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
        #[Autowire('%kernel.environment%')]
        private string $environment,
    ) {
    }

    public function isAllowed(): bool
    {
        return 'dev' === $this->environment;
    }

    /**
     * @param bool|null $fast      null picks the mode from the size of the dump
     * @param bool      $confirmed true skips the confirmation of the import
     * @param bool|null $populate  null asks whether to index the assets
     *
     * @return bool false when the user declined
     */
    public function run(SymfonyStyle $io, string $directory, int $jobs, ?bool $fast, bool $confirmed, ?bool $populate): bool
    {
        if (!$this->isAllowed()) {
            throw new \RuntimeException('Replacing the database is only allowed in the dev environment');
        }

        $config = $this->importer->preflight($directory);
        $target = $this->importer->describeTarget();
        $fast ??= $config->assets > self::FAST_THRESHOLD;

        $io->warning(sprintf(
            'Every table of the database "%s" on "%s" will be emptied (%d workspace(s), about %s asset(s)) and replaced by the %s assets of the dump.',
            $target['database'],
            $target['host'],
            $target['workspaces'],
            number_format($target['assets'], 0, '.', ' '),
            number_format($config->assets, 0, '.', ' '),
        ));
        if (!$confirmed && !$io->confirm('Replace the database?', false)) {
            return false;
        }

        $start = microtime(true);
        $bar = new ProgressBar($io, $config->partCount());
        $bar->setFormat(' %current%/%max% parts [%bar%] %elapsed:6s% %message%');
        $bar->setMessage('starting');
        $bar->start();
        $counts = $this->importer->import($directory, $jobs, $fast, static function (string $step, ?int $part) use ($bar): void {
            if ('part' === $step) {
                $bar->advance();

                return;
            }
            $bar->setMessage($step);
            $bar->display();
        });
        $bar->setMessage('done');
        $bar->finish();
        $io->newLine(2);

        $io->success(sprintf('%s rows loaded in %s (%s mode).', number_format(array_sum($counts), 0, '.', ' '), self::duration(microtime(true) - $start), $fast ? 'fast' : 'safe'));

        $command = 'bin/console fos:elastica:populate --no-debug';
        if (false === $populate || (null === $populate && !$io->confirm('The search index is now out of date. Index the assets in Elasticsearch now?', false))) {
            $io->note('To index the assets later: '.$command);

            return true;
        }

        $process = new Process([PHP_BINARY, '-d', 'memory_limit=2G', $this->projectDir.'/bin/console', 'fos:elastica:populate', '--no-debug', '--no-interaction'], $this->projectDir, ['APP_ENV' => $this->environment], timeout: null);
        $process->mustRun(static function (string $type, string $buffer) use ($io): void {
            $io->write($buffer);
        });

        return true;
    }

    public static function duration(float $seconds): string
    {
        $seconds = (int) round($seconds);

        return match (true) {
            $seconds >= 3600 => sprintf('%dh %02dmin', intdiv($seconds, 3600), intdiv($seconds % 3600, 60)),
            $seconds >= 60 => sprintf('%dmin %02ds', intdiv($seconds, 60), $seconds % 60),
            default => $seconds.'s',
        };
    }

    public static function bytes(int|float $bytes): string
    {
        foreach (['B', 'KB', 'MB', 'GB', 'TB'] as $unit) {
            if ($bytes < 1024 || 'TB' === $unit) {
                return sprintf('B' === $unit ? '%d %s' : '%.1f %s', $bytes, $unit);
            }
            $bytes /= 1024;
        }

        return '';
    }
}
