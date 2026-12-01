<?php

declare(strict_types=1);

use Pest\Mutate\Mutation;
use Pest\Mutate\MutationTest;
use Pest\Mutate\Repositories\TelemetryRepository;
use Pest\Mutate\Support\Configuration\Configuration;
use Pest\Support\Container;
use Symfony\Component\Finder\SplFileInfo;

/**
 * Returns the timeout a mutation gets after an initial test run of the given duration.
 */
function mutationTimeout(float $initialTestSuiteDuration, bool $parallel, int $processes): int
{
    $telemetryRepository = new TelemetryRepository;
    $telemetryRepository->initialTestSuiteDuration($initialTestSuiteDuration);

    Container::getInstance()->add(TelemetryRepository::class, $telemetryRepository);

    $test = new MutationTest(new Mutation(new SplFileInfo(__FILE__, '', ''), 'id', 'SomeMutator', 1, 2, '', ''));

    $configuration = new Configuration(
        coveredOnly: false,
        paths: [],
        pathsToIgnore: [],
        mutators: [],
        classes: [],
        parallel: $parallel,
        processes: $processes,
        profile: false,
        minScore: null,
        ignoreMinScoreOnZeroMutations: false,
        stopOnUntested: false,
        stopOnUncovered: false,
        mutationId: null,
        retry: false,
        everything: false,
    );

    /** @var int */
    return new ReflectionClass($test)->getMethod('calculateTimeout')->invoke($test, $configuration);
}

it('gives a mutation the initial test run duration plus a margin', function (float $duration, int $expected): void {
    expect(mutationTimeout($duration, parallel: false, processes: 1))->toBe($expected);
})->with([
    'margin of 20%' => [100.0, 120],
    'margin of at least 5 seconds' => [10.0, 15],
]);

it('scales the timeout by the number of processes when running in parallel', function (int $processes, int $expected): void {
    expect(mutationTimeout(30.0, parallel: true, processes: $processes))->toBe($expected);
})->with([
    '1 process' => [1, 36],
    '4 processes' => [4, 144],
    '8 processes' => [8, 288],
]);

it('does not scale the timeout when not running in parallel', function (): void {
    expect(mutationTimeout(30.0, parallel: false, processes: 8))->toBe(36);
});
