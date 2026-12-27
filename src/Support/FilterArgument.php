<?php

declare(strict_types=1);

namespace Pest\Mutate\Support;

/**
 * The `--filter` argument handed to a mutant's child process: one regular expression that names the covering tests.
 *
 * Two limits cut off a filter that names very many tests:
 *
 *  - Linux takes at most 131072 bytes for a single argument (MAX_ARG_STRLEN). Past it the child does not start, and
 *    the run ends with `posix_spawn() failed: Argument list too long`.
 *  - PCRE compiles a pattern to at most 64 KB, which some 32 KB of test names reach. PHPUnit selects no test for a
 *    filter that does not compile, so the child fails with "No tests found." and the mutant counts as tested although
 *    nothing ran against it.
 *
 * So the filter is built in the longest form that fits:
 *
 *  1. The tests of a class share its prefix: `Cls::(.*)a|Cls::(.*)b` becomes `Cls::(.*)(a|b)`, which selects the same
 *     tests. The inner parentheses keep the alternation from binding to the whole pattern.
 *  2. Classes collapse to their bare `Cls::` prefix, the heaviest first and as few as needed.
 *  3. Without a form that fits there is no filter, and the whole suite runs against the mutant.
 *
 * The last two select a superset of the covering tests. That cannot turn a killed mutant into a survivor, and it
 * cannot make up a kill either as long as the suite itself is green.
 *
 * @see https://github.com/pestphp/pest/issues/1771
 */
final readonly class FilterArgument
{
    /**
     * Byte budget for the argument, well below what Linux takes.
     */
    public const int BUDGET_BYTES = 98304;

    /**
     * PCRE needs at most four bytes for a character of such a pattern, so a shorter one always compiles. PHP keeps the
     * patterns it has compiled, and most filters of a run are short, so those are not tried.
     */
    private const int ALWAYS_COMPILES_BYTES = 16000;

    /**
     * Holds the fragments whose shape is not recognized. They stay as they are.
     */
    private const string UNRECOGNIZED = "\0unrecognized";

    /**
     * @param  ?string  $argument  null when the whole suite has to run
     * @param  array<string, int>  $widened  collapsed class => the number of its covering tests
     */
    private function __construct(
        public ?string $argument,
        public array $widened,
    ) {}

    /**
     * @param  list<string>  $filters  one regex fragment per covering test
     */
    public static function for(array $filters, int $budget = self::BUDGET_BYTES): self
    {
        /** @var array<string, list<string>> $byClass */
        $byClass = [];

        foreach ($filters as $filter) {
            // The class comes with or without its namespace, whose separators may be quoted.
            if (preg_match('/^([\w\\\\\x80-\xff]+)::\(\.\*\)(.*)$/s', $filter, $matches) === 1) {
                $byClass[$matches[1]][] = $matches[2];
            } else {
                $byClass[self::UNRECOGNIZED][] = $filter;
            }
        }

        $byClass = array_map(static fn (array $tails): array => array_values(array_unique($tails)), $byClass);
        $argument = self::render($byClass, []);

        if (self::fits($argument, $budget)) {
            return new self($argument, []);
        }

        $weights = array_map(static fn (array $tails): int => strlen(implode('|', $tails)), $byClass);
        unset($weights[self::UNRECOGNIZED]);
        arsort($weights);
        $heaviestFirst = array_keys($weights);

        // Each collapse makes the filter shorter, so the smallest number of them that fits is found by halving.
        $tooFew = 0;
        $enough = count($heaviestFirst);

        while ($enough - $tooFew > 1) {
            $half = intdiv($tooFew + $enough, 2);

            if (self::fits(self::render($byClass, array_slice($heaviestFirst, 0, $half)), $budget)) {
                $enough = $half;
            } else {
                $tooFew = $half;
            }
        }

        $collapsed = array_slice($heaviestFirst, 0, $enough);
        $argument = self::render($byClass, $collapsed);

        return new self(
            self::fits($argument, $budget) ? $argument : null,
            array_map(count(...), array_intersect_key($byClass, array_flip($collapsed))),
        );
    }

    /**
     * What a run should say about its filters, or null when this one names exactly the covering tests.
     */
    public function notice(): ?string
    {
        return match (true) {
            $this->argument === null => 'Some mutants are covered by more test classes than one filter can name. The whole suite runs against them.',
            $this->widened !== [] => 'Some mutants are covered by more tests than one filter can name. Whole test classes run against them.',
            default => null,
        };
    }

    /**
     * @param  array<string, list<string>>  $byClass
     * @param  list<string>  $collapsed
     */
    private static function render(array $byClass, array $collapsed): string
    {
        $isCollapsed = array_flip($collapsed);
        $parts = [];

        foreach ($byClass as $class => $tails) {
            $parts[] = match (true) {
                $class === self::UNRECOGNIZED => implode('|', $tails),
                isset($isCollapsed[$class]) => $class.'::',
                default => $class.'::(.*)('.implode('|', $tails).')',
            };
        }

        return '--filter="'.implode('|', $parts).'"';
    }

    private static function fits(string $argument, int $budget): bool
    {
        if (strlen($argument) > $budget) {
            return false;
        }

        if (strlen($argument) < self::ALWAYS_COMPILES_BYTES) {
            return true;
        }

        // PHPUnit takes the quotes around the filter as the delimiters of the pattern. The just-in-time compiler
        // would keep several times the memory for each pattern tried here.
        $jit = ini_set('pcre.jit', '0');
        $compiles = @preg_match(substr($argument, strlen('--filter=')), '') !== false;
        ini_set('pcre.jit', (string) $jit);

        return $compiles;
    }
}
