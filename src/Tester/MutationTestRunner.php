<?php

declare(strict_types=1);

namespace Pest\Mutate\Tester;

use Composer\InstalledVersions;
use Pest\Mutate\Contracts\MutationTestRunner as MutationTestRunnerContract;
use Pest\Mutate\Contracts\Printer;
use Pest\Mutate\Event\Facade;
use Pest\Mutate\MutationSuite;
use Pest\Mutate\MutationTest;
use Pest\Mutate\Plugins\Mutate;
use Pest\Mutate\Repositories\ConfigurationRepository;
use Pest\Mutate\Repositories\MutationRepository;
use Pest\Mutate\Repositories\TelemetryRepository;
use Pest\Mutate\Support\Configuration\Configuration;
use Pest\Mutate\Support\FileFinder;
use Pest\Mutate\Support\MutationGenerator;
use Pest\Plugins\Shard;
use Pest\Support\Container;
use Pest\Support\Coverage;
use Pest\TestSuite;
use Psr\SimpleCache\CacheInterface;
use ReflectionProperty;
use SebastianBergmann\CodeCoverage\CodeCoverage;
use SebastianBergmann\CodeCoverage\Data\ProcessedCodeCoverageData;
use Symfony\Component\Finder\SplFileInfo;

class MutationTestRunner implements MutationTestRunnerContract
{
    private bool $enabled = false;

    private bool $codeCoverageRequested = false;

    private bool $stop = false;

    private bool $emptyShard = false;

    /**
     * @var array<int, string>
     */
    private array $originalArguments;

    /**
     * @var array<int, ?MutationTest>
     */
    private array $runningTests;

    private float $startTime;

    public static function fake(): MutationTestRunnerFake
    {
        $fake = new MutationTestRunnerFake;

        Container::getInstance()->add(MutationTestRunnerContract::class, $fake);

        return $fake;
    }

    public function stopExecution(): void
    {
        $this->stop = true;
    }

    /**
     * @param  array<int, string>  $arguments
     */
    public function setOriginalArguments(array $arguments): void
    {
        $this->originalArguments = $arguments;
    }

    public function enable(): void
    {
        if (getenv(Mutate::ENV_MUTATION_TESTING) !== false) {
            return;
        }

        $this->enabled = true;
    }

    public function isEnabled(): bool
    {
        if (str_starts_with((string) $this->enabled, ConfigurationRepository::FAKE)) {
            return false;
        }

        return $this->enabled;
    }

    public function doNotDisableCodeCoverage(): void
    {
        $this->codeCoverageRequested = true;
    }

    public function isCodeCoverageRequested(): bool
    {
        return $this->codeCoverageRequested;
    }

    public function run(): int
    {
        /** @var TelemetryRepository $telemetryRepository */
        $telemetryRepository = Container::getInstance()->get(TelemetryRepository::class);

        $telemetryRepository->initialTestSuiteDuration($this->initialTestSuiteDuration());

        if (! Coverage::isAvailable() || ! file_exists($reportPath = Coverage::getPath())) {
            Container::getInstance()->get(Printer::class)->reportError('No coverage report found, aborting mutation testing.'); // @phpstan-ignore-line

            return 1;
        }

        $this->clearCacheIfPluginVersionChanged();

        $mutationSuite = MutationSuite::instance();

        Facade::instance()->emitter()->startMutationGeneration($mutationSuite);

        /** @var CodeCoverage|array{basePath: string, codeCoverage: ProcessedCodeCoverageData} $loadedCoverage */
        $loadedCoverage = require $reportPath;

        unlink($reportPath);

        if ($loadedCoverage instanceof CodeCoverage) {
            $coverageData = $loadedCoverage->getData();
        } else {
            // since phpunit/php-code-coverage 14, `--coverage-php` writes an array instead of a
            // serialized CodeCoverage, and its file keys are relative to `basePath`
            $coverageData = $loadedCoverage['codeCoverage'];
            $basePath = $loadedCoverage['basePath'];

            if ($basePath !== '') {
                foreach ($coverageData->coveredFiles() as $relativePath) {
                    $coverageData->renameFile($relativePath, $basePath.DIRECTORY_SEPARATOR.$relativePath);
                }
            }
        }

        $coveredLines = $this->coveredLines($coverageData);

        $files = FileFinder::files($this->getConfiguration()->paths, $this->getConfiguration()->pathsToIgnore);

        /** @var MutationGenerator $generator */
        $generator = Container::getInstance()->get(MutationGenerator::class);

        $rootPath = TestSuite::getInstance()->rootPath;

        // Every file this run considers becomes a shard unit, even when it yields no
        // mutation, so that a sharded run can tell a file added since from one it knows.
        $units = [];

        $recordedTests = $this->recordedTests();
        $unrecorded = [];
        $otherShardFiles = [];

        foreach ($files as $file) {
            $linesToMutate = [];

            if ($this->getConfiguration()->coveredOnly) {

                if (! isset($coveredLines[$file->getRealPath()])) {
                    continue;
                }

                $linesToMutate = array_keys($coveredLines[$file->getRealPath()]);
            }

            // The restriction is applied here rather than through `--path` or `--class`,
            // because passing either of those lifts the `__pest_mutate_only` group and
            // makes every shard run the whole suite instead of only the tests declaring
            // `covers()`.
            $unit = MutationRepository::relativePath($file->getRealPath(), $rootPath);
            $coveringClasses = $this->coveringClasses($coveredLines[$file->getRealPath()] ?? []);

            if (! Shard::owns($unit)) {
                $unrecorded = [...$unrecorded, ...$this->unrecordedTests($unit, $coveringClasses, $recordedTests[$unit] ?? [])];
                $otherShardFiles[] = $file;

                continue;
            }

            $units[$unit] = ['time' => 0.0, 'tests' => $coveringClasses];

            foreach ($generator->generate(
                file: $file,
                mutators: $this->getConfiguration()->mutators,
                linesToMutate: $linesToMutate,
                classesToMutate: $this->getConfiguration()->everything ? [] : $this->getConfiguration()->classes,
            ) as $mutation) {
                if ($this->getConfiguration()->mutationId !== null && $mutation->id !== $this->getConfiguration()->mutationId) {
                    continue;
                }

                $mutationSuite->repository->add($mutation);
            }
        }

        $missing = [...$this->unitsMissingFromShards(array_keys($units)), ...$unrecorded];

        if ($missing !== []) {
            Container::getInstance()->get(Printer::class)->reportError(sprintf( // @phpstan-ignore-line
                'Missing from the shards file: %s. Regenerate it with [--mutate --update-shards].',
                implode(', ', $missing),
            ));

            return 1;
        }

        Facade::instance()->emitter()->finishMutationGeneration($mutationSuite);

        $this->emptyShard = $mutationSuite->repository->count() === 0 && $this->hasMutations($otherShardFiles, $generator);

        if ($this->getConfiguration()->retry) {
            $mutationSuite->repository->sortByEscapedFirst();
        }

        Facade::instance()->emitter()->startMutationSuite($mutationSuite);

        if ($this->getConfiguration()->parallel) {
            $this->runTestsInParallel(
                mutationSuite: $mutationSuite,
                coveredLines: $coveredLines,
                processes: $this->getConfiguration()->processes,
            );
        } else {
            $this->runTests(
                mutationSuite: $mutationSuite,
                coveredLines: $coveredLines,
            );
        }

        $mutationSuite->repository->saveResults();

        $this->writeJsonLog($mutationSuite);

        // A suite cut short by --bail or --stop-on-* holds partial durations, which would
        // make for a badly balanced shards file, so it supplies no units and nothing is
        // written.
        // a unit keeps every class covering its file, not only those covering a mutation
        foreach ($mutationSuite->repository->units($rootPath) as $unit => $data) {
            $units[$unit] = [
                'time' => $data['time'],
                'tests' => array_values(array_unique([...$units[$unit]['tests'] ?? [], ...$data['tests']])),
            ];
        }

        Shard::useTimings(
            $this->stop ? [] : $units,
            ['suite_time' => round($telemetryRepository->getInitialTestSuiteDuration(), 4)],
        );

        Facade::instance()->emitter()->finishMutationSuite($mutationSuite);

        return $this->isMinScoreIsReached($mutationSuite) ? 0 : 1;
    }

    /**
     * Returns the units no shard was assigned. Every shard would mutate them, each
     * running only a part of the tests covering them.
     *
     * @param  array<int, string>  $units
     * @return array<int, string>
     */
    private function unitsMissingFromShards(array $units): array
    {
        $ownership = $this->shardOwnership();

        if ($ownership === null) {
            return [];
        }

        return array_values(array_diff($units, array_keys($ownership)));
    }

    /**
     * Returns the test classes covering each recorded unit, or nothing when the run is
     * not sharded.
     *
     * @return array<string, array<int, string>>
     */
    private function recordedTests(): array
    {
        if ($this->shardOwnership() === null) {
            return [];
        }

        $testSuite = TestSuite::getInstance();

        $path = implode(DIRECTORY_SEPARATOR, [$testSuite->rootPath, $testSuite->testPath, '.pest', Mutate::SHARDS_FILE]);

        /** @var array{units?: array<string, array{tests?: array<int, string>}>} $shards */
        $shards = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);

        return array_map(fn (array $unit): array => $unit['tests'] ?? [], $shards['units'] ?? []);
    }

    /**
     * Returns the test classes that now cover a file mutated by another shard, which
     * therefore does not run them.
     *
     * @param  array<int, string>  $coveringClasses
     * @param  array<int, string>  $recordedClasses
     * @return array<int, string>
     */
    private function unrecordedTests(string $unit, array $coveringClasses, array $recordedClasses): array
    {
        return array_map(
            fn (string $class): string => sprintf('%s covering %s', $class, $unit),
            array_values(array_diff($coveringClasses, $recordedClasses)),
        );
    }

    /**
     * @param  array<int, array<int, string>>  $lines
     * @return list<string>
     */
    private function coveringClasses(array $lines): array
    {
        $tests = array_merge([], ...array_values($lines));

        return array_values(array_unique(array_map(MutationTest::testClass(...), $tests)));
    }

    /**
     * Tells a shard that owns no mutations apart from filters matching nothing at all.
     *
     * @param  array<int, SplFileInfo>  $files
     */
    private function hasMutations(array $files, MutationGenerator $generator): bool
    {
        return array_any($files, fn (SplFileInfo $file): bool => $generator->generate(
            file: $file,
            mutators: $this->getConfiguration()->mutators,
            classesToMutate: $this->getConfiguration()->everything ? [] : $this->getConfiguration()->classes,
        ) !== []);
    }

    /**
     * Returns which units belong to this shard, or null when the run is not sharded.
     *
     * @return array<string, bool>|null
     */
    private function shardOwnership(): ?array
    {
        // `Shard::owns()` answers true for unknown units, and exposes no way to tell them
        // apart. The assignment also lacks units whose tests are gone, unlike the file.
        /** @var array<string, bool>|null $ownership */
        $ownership = new ReflectionProperty(Shard::class, 'ownership')->getValue();

        return $ownership;
    }

    /**
     * Maps every covered line to the ids of the test cases that executed it.
     *
     * @return array<string, array<int, array<int, string>>>
     */
    private function coveredLines(ProcessedCodeCoverageData $coverageData): array
    {
        // since phpunit/php-code-coverage 14.3, test case ids are interned: the hit map of a
        // line is keyed by test index, and `testIds()` resolves an index back to its id
        $testIds = $coverageData->testIds();

        $coveredLines = [];

        foreach ($coverageData->lineCoverage() as $file => $lines) {
            foreach ($lines as $line => $tests) {
                $tests = array_values(array_intersect_key($testIds, $tests ?? []));

                if ($tests === []) {
                    continue;
                }

                $coveredLines[$file][$line] = $tests;
            }
        }

        return $coveredLines;
    }

    /**
     * Returns the duration a mutation's test run is measured against.
     *
     * Each mutation is given a timeout derived from this, so it has to describe the same
     * amount of work whether or not the suite is sharded. A shard only runs part of the
     * suite, so its own initial run is shorter, and mutations that are killed honestly on
     * a full run would be cut off as timeouts instead. The reference duration recorded by
     * the unsharded `--update-shards` run is therefore preferred whenever it is longer.
     *
     * Only ever called once, at the start of the mutation suite: it measures from the
     * start of the process, so calling it again later would fold the mutation suite's own
     * duration into the reference.
     */
    private function initialTestSuiteDuration(): float
    {
        $measured = microtime(true) - $this->startTime;

        $reference = Shard::metadata()['suite_time'] ?? null;

        if (is_numeric($reference) && (float) $reference > $measured) {
            return (float) $reference;
        }

        return $measured;
    }

    /**
     * Writes this run's results, so that sharded runs can be added up afterwards.
     *
     * Shards own disjoint sets of mutations, so summing the counters of every shard
     * reproduces the score of a single unsharded run exactly.
     */
    private function writeJsonLog(MutationSuite $mutationSuite): void
    {
        $path = $this->getConfiguration()->logJson;

        if ($path === null) {
            return;
        }

        $repository = $mutationSuite->repository;

        $directory = dirname($path);

        if (! is_dir($directory)) {
            mkdir($directory, 0755, true);
        }

        file_put_contents($path, json_encode([
            'tested' => $repository->tested(),
            'untested' => $repository->untested(),
            'timeout' => $repository->timedOut(),
            'uncovered' => $repository->uncovered(),
            'not_run' => $repository->notRun(),
            'total' => $repository->total(),
            'score' => round($repository->score(), 2),
        ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR)."\n");
    }

    private function getConfiguration(): Configuration
    {
        return Container::getInstance()->get(ConfigurationRepository::class)->mergedConfiguration(); // @phpstan-ignore-line
    }

    private function isMinScoreIsReached(MutationSuite $mutationSuite): bool
    {
        /** @var ConfigurationRepository $configurationRepository */
        $configurationRepository = Container::getInstance()->get(ConfigurationRepository::class);

        $configuration = $configurationRepository->mergedConfiguration();

        $minScore = $configuration->minScore;

        if ($minScore === null) {
            return true;
        }

        // a shard may well own no mutations, which says nothing about the score
        if ($mutationSuite->repository->count() === 0 && ($configuration->ignoreMinScoreOnZeroMutations || $this->emptyShard)) {
            return true;
        }

        $score = $mutationSuite->score();
        if ($score >= $minScore) {
            return true;
        }

        /** @var Printer $printer */
        $printer = Container::getInstance()->get(Printer::class);

        $printer->reportScoreNotReached($score, $minScore);

        return false;
    }

    /**
     * @param  array<string, array<int, array<int, string>>>  $coveredLines
     */
    private function runTestsInParallel(MutationSuite $mutationSuite, array $coveredLines, int $processes): void
    {
        $tests = [];
        foreach ($mutationSuite->repository->all() as $testCollection) {
            foreach ($testCollection->tests() as $test) {
                $tests[] = $test;
            }
        }

        $this->runningTests = array_fill(1, $processes, null);

        foreach ($tests as $test) {
            if ($this->stop) {
                break;
            }

            while (count(array_filter($this->runningTests, fn (?MutationTest $process): bool => $process instanceof MutationTest)) >= $processes) {
                if ($this->checkRunningTestsHaveFinished()) {
                    continue;
                }

                usleep(1000); // @pest-arch-ignore-line
            }

            $processId = (int) array_key_first(array_filter($this->runningTests, fn (?MutationTest $process): bool => ! $process instanceof MutationTest));
            if ($test->start($coveredLines, $this->getConfiguration(), $this->originalArguments, $processId)) {
                $this->runningTests[$processId] = $test;
            }
        }

        while (! $this->stop && array_filter($this->runningTests, fn (?MutationTest $process): bool => $process instanceof MutationTest) !== []) {
            $this->checkRunningTestsHaveFinished();
        }
    }

    /**
     * @param  array<string, array<int, array<int, string>>>  $coveredLines
     */
    private function runTests(MutationSuite $mutationSuite, array $coveredLines): void
    {
        foreach ($mutationSuite->repository->all() as $testCollection) {
            Facade::instance()->emitter()->startTestCollection($testCollection);

            foreach ($testCollection->tests() as $test) {
                if ($this->stop) {
                    break 2;
                }

                if ($test->start($coveredLines, $this->getConfiguration(), $this->originalArguments)) {
                    while (! $test->hasFinished()) {
                        usleep(1000);
                    }
                }
            }
        }
    }

    private function checkRunningTestsHaveFinished(): bool
    {
        foreach ($this->runningTests as $index => $runningTest) {
            if (! $runningTest instanceof MutationTest) {
                continue;
            }

            if ($runningTest->hasFinished()) {
                $this->runningTests[$index] = null;

                return true;
            }
        }

        return false;
    }

    private function clearCacheIfPluginVersionChanged(): void
    {
        $cache = Container::getInstance()->get(CacheInterface::class);

        $pluginVersion = InstalledVersions::getVersion('pestphp/pest-plugin-mutate');

        /** @var ?string $previousVersion */
        $previousVersion = $cache->get('mutation-plugin-version'); // @phpstan-ignore-line

        if ($previousVersion === null || $previousVersion !== $pluginVersion) {
            $cache->clear(); // @phpstan-ignore-line
        }

        $cache->set('mutation-plugin-version', $pluginVersion); // @phpstan-ignore-line
    }

    public function setStartTime(float $startTime): void
    {
        $this->startTime = $startTime;
    }
}
