<?php

declare(strict_types=1);

use Pest\Mutate\Mutation;
use Pest\Mutate\MutationTest;
use Pest\Mutate\Mutators\Equality\EqualToIdentical;
use Pest\Mutate\Repositories\TelemetryRepository;
use Pest\Mutate\Support\Configuration\Configuration;
use Pest\Mutate\Support\MutationTestResult;
use Pest\Support\Container;
use Symfony\Component\Finder\SplFileInfo;

beforeEach(function (): void {
    // A stand-in for the Pest script. Its first argument says what the child does: how it ends, and whether its
    // events log shows that a test was being prepared.
    $this->script = sys_get_temp_dir().DIRECTORY_SEPARATOR.'pest-mutate-child-'.bin2hex(random_bytes(8)).'.php';
    $this->arguments = $this->script.'.arguments';

    file_put_contents($this->script, <<<'PHP'
        <?php

        [, $ending, $log] = $argv;
        file_put_contents($argv[0].'.arguments', implode("\n", $argv));

        foreach ($argv as $argument) {
            if ($log !== 'no-log' && str_starts_with($argument, '--log-events-text=')) {
                $events = "Test Runner Started\n".($log === 'test' ? "Test Preparation Started (ExampleTest::test_it)\n" : '');
                file_put_contents(substr($argument, strlen('--log-events-text=')), $events);
            }
        }

        if ($ending === 'hang') {
            sleep(60);
        }

        exit($ending === 'pass' ? 0 : 1);
        PHP);

    $this->run = function (array $childArguments): MutationTestResult {
        $telemetry = new TelemetryRepository;
        $telemetry->initialTestSuiteDuration(0.0);
        Container::getInstance()->add(TelemetryRepository::class, $telemetry);

        $mutation = new Mutation(new SplFileInfo(__FILE__, '', basename(__FILE__)), 'id', EqualToIdentical::class, 1, 1, '', __FILE__);
        $test = new MutationTest($mutation);

        $test->start(
            [realpath(__FILE__) => [1 => ['P\\Tests\\ExampleTest::__pest_evaluable_it_runs']]],
            new Configuration(false, [], [], [], [], false, 1, false, null, false, false, false, null, false, false),
            [PHP_BINARY, $this->script, ...$childArguments],
        );

        while (! $test->hasFinished()) {
            usleep(20_000);
        }

        return $test->result();
    };
});

afterEach(function (): void {
    foreach ([$this->script, $this->arguments] as $file) {
        if (is_file($file)) {
            unlink($file);
        }
    }
});

it('scores a mutant by whether its child got as far as a test', function (string $ending, string $log, MutationTestResult $result): void {
    expect(($this->run)([$ending, $log]))->toBe($result);
})->with([
    'failed in a test' => ['fail', 'test', MutationTestResult::Tested],
    'failed before any test' => ['fail', 'no-test', MutationTestResult::Untested],
    'failed without writing a log' => ['fail', 'no-log', MutationTestResult::Untested],
    'passed' => ['pass', 'test', MutationTestResult::Untested],
    'ran out of time in a test' => ['hang', 'test', MutationTestResult::Timeout],
    'ran out of time before any test' => ['hang', 'no-test', MutationTestResult::Untested],
]);

it('gives each child one events log of its own, whatever the run was given', function (): void {
    ($this->run)(['pass', 'test', '--log-events-text', 'run-events.txt', '--log-events-text=other.txt', '--colors=never']);

    $arguments = explode("\n", (string) file_get_contents($this->arguments));
    $logs = array_values(array_filter($arguments, fn (string $argument): bool => str_contains($argument, 'events')));

    expect($arguments)->toContain('--colors=never')
        ->and($logs)->toHaveCount(1)
        ->and($logs[0])->toStartWith('--log-events-text='.sys_get_temp_dir())
        ->and(substr($logs[0], strlen('--log-events-text=')))->not->toBeFile();
});

it('leaves out what a mutant run cannot carry', function (array $given, array $kept): void {
    ($this->run)(['pass', 'test', ...$given]);

    $arguments = explode("\n", (string) file_get_contents($this->arguments));

    // The three leading ones are the script's own; the rest, less what every child is given.
    $given = array_filter(array_slice($arguments, 3), fn (string $argument): bool => preg_match('/^--(log-events-text=|bail$|filter=)/', $argument) !== 1);

    expect(array_values($given))->toBe($kept);
})->with([
    'telemetry' => [['--with-telemetry', '--colors=never'], ['--colors=never']],
    'short parallel option' => [['-p', '--processes=2', '--colors=never'], ['--colors=never']],
    'short parallel option, spaced processes' => [['-p', '--processes', '2', '--colors=never'], ['--colors=never']],
    'processes without it' => [['--processes=2'], ['--processes=2']],
]);
