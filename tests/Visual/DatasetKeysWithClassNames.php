<?php

declare(strict_types=1);

use Symfony\Component\Process\Process;

test('a mutant covered only by dataset keys that hold a class name runs its covering tests', function (): void {
    expect(mutationTestOutput('DatasetKeyNames'))
        ->toContain('Mutations: 3 untested, 1 tested');
});

test('a mutant runs only the dataset case selected by the parent filter', function (): void {
    $trace = tempnam(sys_get_temp_dir(), 'pest-mutate-dataset-');
    expect($trace)->toBeString();

    try {
        $process = new Process(
            [PHP_BINARY, 'vendor/bin/pest', 'tests/.tests/DatasetKeyNames', '--mutate', '--filter=Small', '--colors=never'],
            dirname(__DIR__, 2),
            ['XDEBUG_MODE' => 'coverage', 'PEST_PLUGIN_INTERNAL_TEST_SUITE' => '1', 'PEST_DATASET_TRACE' => $trace],
        );
        $process->mustRun();

        expect($process->getOutput())->toContain('Mutations: 3 untested, 1 tested')
            ->and(file($trace, FILE_IGNORE_NEW_LINES))->toBe(array_fill(0, 4, '10'));
    } finally {
        unlink($trace);
    }
});
