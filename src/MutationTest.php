<?php

declare(strict_types=1);

namespace Pest\Mutate;

use ParaTest\Options;
use Pest\Mutate\Event\Facade;
use Pest\Mutate\Plugins\Mutate;
use Pest\Mutate\Repositories\TelemetryRepository;
use Pest\Mutate\Support\Configuration\Configuration;
use Pest\Mutate\Support\MutationTestResult;
use Pest\Support\Container;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class MutationTest
{
    private MutationTestResult $result = MutationTestResult::None;

    private ?float $start = null;

    private ?float $finish = null;

    private Process $process;

    private string $eventsPath;

    public function __construct(public readonly Mutation $mutation) {}

    /**
     * A run that stops early leaves children it never reads the logs of.
     */
    public function __destruct()
    {
        if (isset($this->eventsPath) && is_file($this->eventsPath)) {
            $this->process->stop(0);

            unlink($this->eventsPath);
        }
    }

    public function getId(): string
    {
        return $this->mutation->id;
    }

    public function result(): MutationTestResult
    {
        return $this->result;
    }

    public function updateResult(MutationTestResult $result): void
    {
        $this->result = $result;
    }

    /**
     * @param  array<string, array<int, array<int, string>>>  $coveredLines
     * @param  array<int, string>  $originalArguments
     */
    public function start(array $coveredLines, Configuration $configuration, array $originalArguments, ?int $processId = null): bool
    {
        // TODO: we should pass the tests to run in another way, maybe via cache, mutation or env variable
        $filters = [];
        foreach (range($this->mutation->startLine, $this->mutation->endLine) as $lineNumber) {
            foreach ($coveredLines[$this->mutation->file->getRealPath()][$lineNumber] ?? [] as $test) {
                if (preg_match('/\\\\([a-zA-Z0-9]*)::(__pest_evaluable_)?([^#]*)"?/', $test, $matches) !== 1) {
                    continue;
                }

                if ($matches[2] === '__pest_evaluable_') {
                    $filters[] = $matches[1].'::(.*)'.str_replace(['__', '_'], ['.{1,2}', '.'], $matches[3]);
                } else {
                    $filters[] = $matches[1].'::(.*)'.$matches[3];
                }
            }
        }
        $filters = array_unique($filters);

        if ($filters === []) {
            $this->updateResult(MutationTestResult::Uncovered);

            Facade::instance()->emitter()->mutationUncovered($this);

            return false;
        }

        $envs = [
            Mutate::ENV_MUTATION_TESTING => $this->mutation->file->getRealPath(),
            Mutate::ENV_MUTATION_FILE => $this->mutation->modifiedSourcePath,
        ];

        if ($processId !== null) {
            $envs['PARATEST'] = '1';
            $envs[Options::ENV_KEY_TOKEN] = (string) $processId;
            $envs[Options::ENV_KEY_UNIQUE_TOKEN] = uniqid($processId.'_');
            $envs['LARAVEL_PARALLEL_TESTING'] = '1';
        }

        $this->eventsPath = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-mutate-events-'.bin2hex(random_bytes(8));

        // TODO: filter arguments to remove unnecessary stuff (Teamcity, Coverage, etc.)
        $process = new Process(
            command: [
                ...$this->childArguments($originalArguments),
                '--log-events-text='.$this->eventsPath,
                '--bail',
                '--filter="'.implode('|', $filters).'"',
            ],
            env: $envs,
            timeout: $this->calculateTimeout(),
        );

        $this->start = microtime(true);

        $process->start();

        $this->process = $process;

        return true;
    }

    /**
     * The run's arguments without what a mutant's run cannot carry: coverage options; the run's own events log, as
     * each mutant writes its own; `--with-telemetry`, which prefixes each line of that log; and `-p`, with its
     * `--processes`, as ParaTest cannot write an events log.
     *
     * @param  array<int, string>  $originalArguments
     * @return array<int, string>
     */
    private function childArguments(array $originalArguments): array
    {
        $arguments = [];
        $isValue = false;
        $isParallel = in_array('-p', $originalArguments, true);

        foreach ($originalArguments as $argument) {
            if ($isValue) {
                $isValue = false;

                continue;
            }

            if ($argument === '--log-events-text' || ($isParallel && $argument === '--processes')) {
                $isValue = true;

                continue;
            }

            if (str_starts_with($argument, '--coverage') || str_starts_with($argument, '--log-events-text=')) {
                continue;
            }

            if ($argument === '--with-telemetry' || ($isParallel && ($argument === '-p' || str_starts_with($argument, '--processes=')))) {
                continue;
            }

            $arguments[] = $argument;
        }

        return $arguments;
    }

    /**
     * Whether the child got as far as preparing a test. A child that did not, for example one that rejected an
     * option, selected no test or failed while the suite loaded, says nothing about the mutation. PHPUnit writes
     * each event as it happens, so the log is there for a child that was stopped too. Removes the log.
     */
    private function ranATest(): bool
    {
        if (! is_file($this->eventsPath)) {
            return false;
        }

        $events = (string) file_get_contents($this->eventsPath);

        unlink($this->eventsPath);

        return preg_match('/^Test Preparation Started \(/m', $events) === 1;
    }

    private function calculateTimeout(): int
    {
        /** @var TelemetryRepository $telemetryRepository */
        $telemetryRepository = Container::getInstance()->get(TelemetryRepository::class);

        $initialTestSuiteDuration = $telemetryRepository->getInitialTestSuiteDuration();

        return (int) ($initialTestSuiteDuration + max(5, $initialTestSuiteDuration * 0.2));
    }

    public function hasFinished(): bool
    {
        try {
            if ($this->process->isRunning()) {
                $this->process->checkTimeout();

                return false;
            }
        } catch (ProcessTimedOutException) {
            if ($this->ranATest()) {
                $this->updateResult(MutationTestResult::Timeout);

                Facade::instance()->emitter()->mutationTimedOut($this);
            } else {
                $this->updateResult(MutationTestResult::Untested);

                Facade::instance()->emitter()->mutationEscaped($this);
            }

            $this->finish = microtime(true);

            return true;
        }

        $ranATest = $this->ranATest();

        if ($this->process->isSuccessful() || ! $ranATest) {
            $this->updateResult(MutationTestResult::Untested);

            Facade::instance()->emitter()->mutationEscaped($this);

            $this->finish = microtime(true);

            return true;
        }

        $this->updateResult(MutationTestResult::Tested);

        Facade::instance()->emitter()->mutationTested($this);

        $this->finish = microtime(true);

        return true;
    }

    public function duration(): float
    {
        if ($this->start === null) {
            return 0;
        }
        if ($this->finish === null) {
            return 0;
        }

        return $this->finish - $this->start;
    }

    /**
     * @param  array<string, string>  $results
     */
    public function lastRunResult(array $results): MutationTestResult
    {
        return MutationTestResult::from($results[$this->getId()] ?? 'none');
    }
}
