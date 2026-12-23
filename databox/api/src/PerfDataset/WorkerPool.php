<?php

declare(strict_types=1);

namespace App\PerfDataset;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\Process\Process;

/**
 * Runs the units of work of a dataset (generating or loading a part) in child processes.
 *
 * PHP has no threads and the API image has no pcntl: each unit is one run of the hidden
 * worker command, which prints its result as a line of JSON.
 */
final readonly class WorkerPool
{
    public const string WORKER_COMMAND = 'app:perf-dataset:worker';

    public function __construct(
        #[Autowire('%kernel.project_dir%')]
        private string $projectDir,
        #[Autowire('%kernel.environment%')]
        private string $environment,
        #[Autowire('%kernel.debug%')]
        private bool $debug,
    ) {
    }

    /**
     * @param list<list<string>>                                      $tasks  arguments of the worker command, one list per unit
     * @param callable(int $task, array<string, mixed> $result): void $onDone
     */
    public function run(array $tasks, int $jobs, callable $onDone, string $memoryLimit = '1G'): void
    {
        /** @var array<int, Process> $running */
        $running = [];
        $next = 0;
        $total = count($tasks);

        while ($next < $total || [] !== $running) {
            while (count($running) < $jobs && $next < $total) {
                $process = new Process([
                    PHP_BINARY,
                    // Not inherited from this process, and the default one of the image may be too low
                    '-d', 'memory_limit='.$memoryLimit,
                    $this->projectDir.'/bin/console',
                    self::WORKER_COMMAND,
                    ...$tasks[$next],
                    '--no-interaction',
                    // Same container as this process: a non-debug one is never refreshed, and may predate the command
                ], $this->projectDir, ['APP_ENV' => $this->environment, 'APP_DEBUG' => $this->debug ? '1' : '0'], timeout: null);
                $process->start();
                $running[$next++] = $process;
            }

            foreach ($running as $task => $process) {
                if ($process->isRunning()) {
                    continue;
                }
                unset($running[$task]);
                if (!$process->isSuccessful()) {
                    foreach ($running as $other) {
                        $other->stop(0);
                    }

                    throw new \RuntimeException(sprintf("Worker \"%s\" failed with exit code %s:\n%s", implode(' ', $tasks[$task]), $process->getExitCode() ?? 'none', trim(substr($process->getErrorOutput().$process->getOutput(), -3000))));
                }
                $lines = array_filter(explode("\n", trim($process->getOutput())));
                $onDone($task, json_decode((string) end($lines), true) ?? []);
            }

            if ([] !== $running) {
                usleep(50_000);
            }
        }
    }
}
