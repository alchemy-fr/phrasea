<?php

declare(strict_types=1);

namespace App\Command\PerfDataset;

use App\PerfDataset\AssetPartGenerator;
use App\PerfDataset\DatasetConfig;
use App\PerfDataset\FooterWriter;
use App\PerfDataset\HeaderWriter;
use App\PerfDataset\ImportFlow;
use App\PerfDataset\KeycloakProvisioner;
use App\PerfDataset\KeycloakScript;
use App\PerfDataset\Skeleton;
use App\PerfDataset\WorkerPool;
use App\Security\Secrets\SecretsManager;
use Symfony\Component\Console\Attribute\Argument;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\ProgressBar;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

#[AsCommand(name: 'app:perf-dataset:generate', description: 'Generates a SQL dump of a whole workspace with the given number of assets, to test the application under load')]
final class PerfDatasetGenerateCommand extends Command
{
    /**
     * Below this number of assets, the tables hanging off assets cannot all get rows.
     */
    private const int MIN_ASSETS = 100;

    public function __construct(
        private readonly KeycloakProvisioner $keycloakProvisioner,
        private readonly SecretsManager $secretsManager,
        private readonly WorkerPool $workerPool,
        private readonly ImportFlow $importFlow,
        #[Autowire('%kernel.project_dir%')]
        private readonly string $projectDir,
    ) {
        parent::__construct();
    }

    public function __invoke(
        SymfonyStyle $io,
        #[Argument('Number of assets to generate')]
        int $assets,
        #[Option('Directory of the dump (default: var/perf-dataset/<assets>-<seed>)', name: 'output-dir')]
        ?string $outputDir = null,
        #[Option('Seed of the random values: the same seed gives the same dataset', name: 'seed')]
        int $seed = 1,
        #[Option('Density of the rows of an asset: rich, standard or lean (default: by number of assets)', name: 'preset')]
        ?string $preset = null,
        #[Option('Share of the attribute values of the preset to write, from 0 to 1', name: 'attribute-fill')]
        ?string $attributeFill = null,
        #[Option('Renditions per asset, source included, from 1 to 4', name: 'renditions')]
        ?int $renditions = null,
        #[Option('Share of the source files having metadata, from 0 to 1', name: 'metadata-ratio')]
        ?string $metadataRatio = null,
        #[Option('Number of processes generating the parts', name: 'jobs')]
        int $jobs = 1,
        #[Option('Assets per part of the dump (a multiple of 1000)', name: 'part-size')]
        int $partSize = 250_000,
        #[Option('Compression level of the parts, 0 for plain SQL', name: 'gzip-level')]
        int $gzipLevel = 1,
        #[Option('Keep the parts already generated in the directory', name: 'resume')]
        bool $resume = false,
        #[Option('Number of users to create in Keycloak', name: 'users')]
        int $users = 40,
        #[Option('Number of groups to create in Keycloak', name: 'groups')]
        int $groups = 8,
        #[Option('Prefix of the names of the users and groups', name: 'user-prefix')]
        string $userPrefix = 'perf-',
        #[Option('Password given to the users (none by default: they cannot log in)', name: 'user-password')]
        ?string $userPassword = null,
        #[Option('Do not call Keycloak: the users and groups get made-up identifiers', name: 'no-keycloak')]
        bool $noKeycloak = false,
        #[Option('Multiplier of the size of the tables that do not follow the number of assets (shares, baskets, logs…)', name: 'cap-scale')]
        string $capScale = '1',
        #[Option('Date of the most recent asset, YYYY-MM-DD (default: today)', name: 'end-date')]
        ?string $endDate = null,
        #[Option('Replace the database with the dump without asking (dev only)', name: 'import')]
        bool $import = false,
        #[Option('Index the assets in Elasticsearch after the import without asking (dev only)', name: 'populate')]
        bool $populate = false,
    ): int {
        if ($assets < self::MIN_ASSETS) {
            $io->error(sprintf('At least %d assets are needed to fill every table.', self::MIN_ASSETS));

            return Command::INVALID;
        }
        if ($import && !$this->importFlow->isAllowed()) {
            $io->error('--import replaces the whole database: it is only allowed in the dev environment.');

            return Command::INVALID;
        }
        // The dev image runs with 128M, far below the vocabulary and the buffers of a part
        ini_set('memory_limit', '1G');

        $directory = rtrim($outputDir ?? sprintf('%s/var/perf-dataset/%d-%d', $this->projectDir, $assets, $seed), '/');
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            $io->error(sprintf('Cannot create "%s".', $directory));

            return Command::FAILURE;
        }

        if ($resume && is_file($directory.'/'.DatasetConfig::MANIFEST)) {
            $config = DatasetConfig::read($directory);
            if ($config->assets !== $assets || $config->seed !== $seed) {
                $io->error(sprintf('The dump in "%s" was started for %d assets with seed %d: it cannot be resumed with other values.', $directory, $config->assets, $config->seed));

                return Command::INVALID;
            }
            if (!DatasetConfig::hasCurrentColumns($directory)) {
                $io->error(sprintf('The dump in "%s" was started before a change of the database schema: its parts cannot be completed. Generate it again without --resume.', $directory));

                return Command::INVALID;
            }
            $io->note('Resuming: the options and the Keycloak accounts of the first run are kept.');
        } else {
            $presetName = $preset ?? DatasetConfig::presetFor($assets);
            if (!isset(DatasetConfig::PRESETS[$presetName])) {
                $io->error(sprintf('Unknown preset "%s": use one of %s.', $presetName, implode(', ', array_keys(DatasetConfig::PRESETS))));

                return Command::INVALID;
            }
            $density = DatasetConfig::PRESETS[$presetName];

            try {
                $endAt = null !== $endDate
                    ? (new \DateTimeImmutable($endDate.' 12:00:00', new \DateTimeZone('UTC')))->getTimestamp()
                    : intdiv(time(), 3600) * 3600;
            } catch (\DateMalformedStringException) {
                $io->error(sprintf('Invalid end date "%s": expected YYYY-MM-DD.', $endDate));

                return Command::INVALID;
            }

            /** @param array{users: list<array{id: string, username: string}>, groups: list<array{id: string, name: string}>} $accounts */
            $createConfig = static fn (array $accounts): DatasetConfig => new DatasetConfig(
                $assets,
                $seed,
                $presetName,
                $density['tier'],
                max(0.0, min(1.0, (float) ($attributeFill ?? 1))),
                max(1, min(4, $renditions ?? $density['renditions'])),
                max(0.0, min(1.0, (float) ($metadataRatio ?? $density['metadata']))),
                $density['storyEvery'],
                $partSize,
                max(0, min(9, $gzipLevel)),
                max(0.0, (float) $capScale),
                $endAt,
                $accounts['users'],
                $accounts['groups'],
            );

            try {
                // The options are checked on made-up accounts, as many as asked: nothing is created in Keycloak for a dataset that cannot be generated
                $config = $createConfig(KeycloakProvisioner::synthetic($users, $groups, $userPrefix, $seed));
            } catch (\InvalidArgumentException $e) {
                $io->error($e->getMessage());

                return Command::INVALID;
            }

            $io->section($noKeycloak ? 'Users and groups (made up)' : 'Users and groups in Keycloak');
            if (!$noKeycloak) {
                $bar = new ProgressBar($io, $users + $groups);
                $config = $createConfig($this->keycloakProvisioner->provision($users, $groups, $userPrefix, $userPassword, static fn () => $bar->advance()));
                $bar->finish();
                $io->newLine(2);
            }

            foreach (glob($directory.'/*.sql*') ?: [] as $stale) {
                unlink($stale);
            }
            $config->write($directory);
        }
        KeycloakScript::write($config, $directory);

        $estimate = $config->estimate();
        $io->section('Dataset');
        $io->definitionList(
            ['Assets' => number_format($config->assets, 0, '.', ' ')],
            ['Preset' => sprintf('%s (attribute fill %d%%, %d rendition(s) per asset, metadata on %d%% of the files)', $config->preset, round($config->attributeFill * 100), $config->renditions, round($config->metadataRatio * 100))],
            ['Users / groups' => sprintf('%d / %d', count($config->users), count($config->groups))],
            ['Parts' => sprintf('%d of %s assets, %d process(es)', $config->partCount(), number_format($config->partSize, 0, '.', ' '), max(1, $jobs))],
            ['Estimated rows' => '~'.number_format($estimate['rows'], 0, '.', ' ')],
            ['Estimated dump size' => '~'.ImportFlow::bytes($config->gzipLevel > 0 ? $estimate['gz'] : $estimate['raw'])],
            ['Estimated database size' => '~'.ImportFlow::bytes($estimate['db'])],
            ['Directory' => $directory],
        );
        $free = disk_free_space($directory);
        $needed = $config->bytesToWrite($directory);
        if (false !== $free && $free < $needed * 1.2) {
            $io->error(sprintf('Not enough disk space in "%s": %s free, about %s needed.', $directory, ImportFlow::bytes($free), ImportFlow::bytes($needed)));

            return Command::FAILURE;
        }

        $start = microtime(true);
        $counts = [];
        $add = static function (array $written) use (&$counts): void {
            foreach ($written as $table => $count) {
                $counts[$table] = ($counts[$table] ?? 0) + (int) $count;
            }
        };

        $skeleton = Skeleton::build($config);
        $add(new HeaderWriter($skeleton, $this->secretsManager->encryptSecret(...))->write($directory));

        $pending = [];
        for ($part = 0; $part < $config->partCount(); ++$part) {
            if (!$resume || !is_file($directory.'/'.$config->partFile($part))) {
                $pending[] = $part;
            }
        }
        $bar = new ProgressBar($io, $config->partCount());
        $bar->setFormat(' %current%/%max% parts [%bar%] %percent:3s%% %elapsed:6s% / %estimated:-6s%');
        $bar->start();
        $bar->advance($config->partCount() - count($pending));
        if ($jobs <= 1) {
            $generator = new AssetPartGenerator($skeleton);
            foreach ($pending as $part) {
                $add($generator->generate($part, $directory));
                $bar->advance();
            }
        } else {
            $this->workerPool->run(
                array_map(static fn (int $part): array => ['generate', $directory, (string) $part], $pending),
                $jobs,
                static function (int $task, array $result) use ($add, $bar): void {
                    $add($result['counts'] ?? []);
                    $bar->advance();
                },
            );
        }
        $bar->finish();
        $io->newLine(2);

        $add(new FooterWriter($skeleton)->write($directory));

        $elapsed = microtime(true) - $start;
        $size = 0;
        foreach ($config->files() as $file) {
            $size += (int) filesize($directory.'/'.$file);
        }
        $stats = ['bytes' => $size, 'seconds' => round($elapsed, 1)];
        if (count($pending) === $config->partCount()) {
            ksort($counts);
            // The rows of a part kept by --resume are not counted: a partial count would pass for the one of the dump
            $stats = ['rows' => $counts, ...$stats];
        }
        $config->write($directory, $stats);

        $written = 0;
        foreach ($pending as $part) {
            $written += min($config->partSize, $config->assets - $part * $config->partSize);
        }
        $io->success(sprintf(
            '%s assets written in %s (%s assets/s): %s in %d file(s).',
            number_format($written, 0, '.', ' '),
            ImportFlow::duration($elapsed),
            number_format((int) ($written / max(0.001, $elapsed)), 0, '.', ' '),
            ImportFlow::bytes($size),
            count($config->files()),
        ));

        if (!$this->importFlow->isAllowed()) {
            $io->note(sprintf(
                "To load it into an empty Databox schema:\n%s %s/*.sql%s | psql \"\$DATABASE_URL\"\nOn a stack with another Keycloak, create its users and groups first with %s/%s (see its header).",
                $config->gzipLevel > 0 ? 'zcat' : 'cat',
                $directory,
                $config->gzipLevel > 0 ? '.gz' : '',
                $directory,
                KeycloakScript::FILE,
            ));

            return Command::SUCCESS;
        }

        if (!$this->importFlow->run($io, $directory, max(1, $jobs), null, $import, $populate ? true : null)) {
            $io->note(sprintf('To import it later: bin/console app:perf-dataset:import %s', $directory));
        }

        return Command::SUCCESS;
    }
}
