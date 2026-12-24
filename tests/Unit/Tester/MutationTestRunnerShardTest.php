<?php

declare(strict_types=1);

use Pest\Mutate\MutationSuite;
use Pest\Mutate\Repositories\ConfigurationRepository;
use Pest\Mutate\Tester\MutationTestRunner;
use Pest\Plugins\Shard;
use Pest\Support\Container;

/**
 * @param  array<string, bool>|null  $ownership
 */
function withShardOwnership(?array $ownership, Closure $callback): void
{
    $property = new ReflectionProperty(Shard::class, 'ownership');
    $previous = $property->getValue();
    $property->setValue(null, $ownership);

    try {
        $callback();
    } finally {
        $property->setValue(null, $previous);
    }
}

it('finds the units no shard was assigned', function (?array $ownership, array $expected): void {
    withShardOwnership($ownership, function () use ($expected): void {
        $method = new ReflectionMethod(MutationTestRunner::class, 'unitsMissingFromShards');

        expect($method->invoke(new MutationTestRunner, ['src/Known.php', 'src/New.php']))->toBe($expected);
    });
})->with([
    'not sharded' => [null, []],
    'sharded' => [['src/Known.php' => true], ['src/New.php']],
    'assigned to another shard' => [['src/Known.php' => false, 'src/New.php' => false], []],
]);

it('reports the classes covering a file mutated elsewhere that were not recorded for it', function (): void {
    $method = new ReflectionMethod(MutationTestRunner::class, 'unrecordedTests');

    expect($method->invoke(new MutationTestRunner, 'src/A.php', ['Tests\\OldTest', 'Tests\\NewTest'], ['Tests\\OldTest']))
        ->toBe(['Tests\\NewTest covering src/A.php']);
});

it('collects the test classes covering any line of a file', function (): void {
    $method = new ReflectionMethod(MutationTestRunner::class, 'coveringClasses');

    expect($method->invoke(new MutationTestRunner, [
        3 => ['P\\Tests\\ATest::__pest_evaluable_it_works'],
        4 => ['P\\Tests\\ATest::__pest_evaluable_it_works', 'Tests\\BTest::test_b'],
    ]))->toBe(['Tests\\ATest', 'Tests\\BTest']);
});

it('holds only an empty shard exempt from the minimum score', function (bool $emptyShard): void {
    $container = Container::getInstance();
    $previous = $container->get(ConfigurationRepository::class);

    $configuration = new ConfigurationRepository;
    $configuration->globalConfiguration()->min(100);
    $container->add(ConfigurationRepository::class, $configuration);

    try {
        $runner = new MutationTestRunner;
        new ReflectionProperty($runner, 'emptyShard')->setValue($runner, $emptyShard);

        $method = new ReflectionMethod($runner, 'isMinScoreIsReached');

        ob_start();
        $result = $method->invoke($runner, new MutationSuite);
        ob_end_clean();

        expect($result)->toBe($emptyShard);
    } finally {
        $container->add(ConfigurationRepository::class, $previous);
    }
})->with([true]);
