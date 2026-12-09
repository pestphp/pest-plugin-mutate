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
use PHPUnit\Util\Sanitizer;
use RuntimeException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

class MutationTest
{
    private const array RUN_FILTER_OPTION_NAMES = ['--fi', '--fil', '--filt', '--filte', '--filter'];

    private MutationTestResult $result = MutationTestResult::None;

    private ?float $start = null;

    private ?float $finish = null;

    private Process $process;

    public function __construct(public readonly Mutation $mutation) {}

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
        $methodsByClass = [];
        $hasDatasets = false;
        foreach (range($this->mutation->startLine, $this->mutation->endLine) as $lineNumber) {
            foreach ($coveredLines[$this->mutation->file->getRealPath()][$lineNumber] ?? [] as $test) {
                [$methodId, $dataset] = array_pad(explode('#', $test, 2), 2, null);
                if (preg_match('/^([^:#]*\\\\[a-zA-Z0-9]*)::(__pest_evaluable_)?([^#]*)"?/', $methodId, $matches) !== 1) {
                    continue;
                }

                $suffix = '';
                if ($dataset !== null) {
                    $hasDatasets = true;
                    $datasetName = (string) (int) $dataset === $dataset
                        ? '#'.$dataset
                        : '"'.Sanitizer::sanitizeControlCharacters($dataset).'"';
                    $suffix = preg_quote(' with data set '.$datasetName, '"');
                }

                if ($matches[2] === '__pest_evaluable_') {
                    $methodsByClass[preg_quote((string) preg_replace('/^P\\\\/', '', $matches[1]), '"')][] = str_replace(['__', '_'], ['.{1,2}', '.'], $matches[3]).$suffix;
                } else {
                    $methodsByClass[preg_quote($matches[1], '"')][] = preg_quote($matches[3], '"').$suffix;
                }
            }
        }

        if ($methodsByClass === []) {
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

        $filteredArguments = $this->childArguments($originalArguments);

        // TODO: filter arguments to remove unnecessary stuff (Teamcity, Coverage, etc.)
        $process = new Process(
            command: [
                ...$filteredArguments,
                '--bail',
                ...$this->filterArguments($methodsByClass, $hasDatasets),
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
     * @param  array<string, array<int, string>>  $methodsByClass
     * @return array<int, string>
     */
    private function filterArguments(array $methodsByClass, bool $hasDatasets): array
    {
        $testsOfEachClass = [];
        foreach ($methodsByClass as $class => $methods) {
            $testsOfEachClass[] = $class.'::(?:'.implode('|', array_unique($methods)).')';
        }

        $filter = '"^(?:'.implode('|', $testsOfEachClass).')$"';
        if (@preg_match($filter, '') !== false) {
            return ['--filter='.$filter];
        }

        if ($hasDatasets) {
            throw new RuntimeException('The mutant filter exceeds the regular expression limit and cannot preserve the selected datasets.');
        }

        $filter = '"^(?:'.implode('|', array_keys($methodsByClass)).')::"';

        return @preg_match($filter, '') !== false ? ['--filter='.$filter] : [];
    }

    /**
     * @param  array<int, string>  $originalArguments
     * @return array<int, string>
     */
    private function childArguments(array $originalArguments): array
    {
        $kept = [];
        $skipValue = false;

        foreach ($originalArguments as $argument) {
            if ($skipValue) {
                $skipValue = false;

                continue;
            }

            $parts = explode('=', trim($argument));

            if (in_array($parts[0], self::RUN_FILTER_OPTION_NAMES, true)) {
                $skipValue = ($parts[1] ?? '') === '';

                continue;
            }

            if (str_starts_with(trim($argument), '--coverage')) {
                continue;
            }

            $kept[] = $argument;
        }

        return $kept;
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
            $this->updateResult(MutationTestResult::Timeout);

            Facade::instance()->emitter()->mutationTimedOut($this);

            $this->finish = microtime(true);

            return true;
        }

        if ($this->process->isSuccessful()) {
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
