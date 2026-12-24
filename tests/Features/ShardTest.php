<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

it('refuses to shard a mutation run without recorded units', function (string ...$shard): void {
    $process = new Process(
        ['php', 'vendor/bin/pest', 'tests/.tests/Tested', '--mutate', ...$shard],
        dirname(__DIR__, 2),
        ['PEST_PLUGIN_INTERNAL_TEST_SUITE' => 1, 'PARATEST' => false],
    );

    $process->run();

    expect($process->getExitCode())->not->toBe(0)
        ->and($process->getOutput().$process->getErrorOutput())->toContain('mutation-shards.json');
})->with([
    'joined' => ['--shard=1/2'],
    'separate' => ['--shard', '1/2'],
]);
