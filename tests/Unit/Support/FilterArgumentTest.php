<?php

declare(strict_types=1);

use Pest\Mutate\Support\FilterArgument;

/** Whether PCRE takes the filter, which PHPUnit uses with the quotes around it as delimiters. */
function compiles(string $argument): bool
{
    return @preg_match(substr($argument, strlen('--filter=')), '') !== false;
}

/** Whether PHPUnit would select a test by the filter. */
function selects(?string $argument, string $testName): bool
{
    return preg_match(substr((string) $argument, strlen('--filter=')), $testName) === 1;
}

/** The fragments of one test with a long name in each of a number of classes. */
function fragmentsOfClasses(int $classes): array
{
    return array_map(
        static fn (int $number): string => sprintf('TheReportOfRegion%04dTest::(.*)it_names_the_total_of_the_month_and_leaves_the_rest_of_the_page_as_it_stood_before', $number),
        range(1, $classes),
    );
}

it('factors a shared class prefix', function (): void {
    $filter = FilterArgument::for([
        'SizeHelperTest::(.*)it_is_small',
        'SizeHelperTest::(.*)it_is_large',
    ]);

    expect($filter->argument)->toBe('--filter="SizeHelperTest::(.*)(it_is_small|it_is_large)"')
        ->and($filter->widened)->toBe([]);
});

it('factors losslessly: the factored form selects exactly what the naive form selected', function (): void {
    $fragments = [
        'SizeHelperTest::(.*)it_is_small',
        'SizeHelperTest::(.*)it_is_large',
        'AgeHelperTest::(.*)it_is_adult',
    ];

    $names = [
        'Tests\Unit\SizeHelperTest::it_is_small',
        'Tests\Unit\SizeHelperTest::it_is_large',
        'Tests\Unit\AgeHelperTest::it_is_adult',
        'Tests\Unit\SizeHelperTest::it_is_medium',   // never selected by either form
        'Tests\Unit\OtherTest::it_is_small',         // another class, same test name
    ];

    $naive = '--filter="'.implode('|', $fragments).'"';
    $factored = FilterArgument::for($fragments)->argument;

    $before = array_values(array_filter($names, fn (string $name): bool => selects($naive, $name)));
    $after = array_values(array_filter($names, fn (string $name): bool => selects($factored, $name)));

    expect($after)->toBe($before)->toHaveCount(3);
});

it('keeps the inner parentheses, without which the alternation would bind to the whole pattern', function (): void {
    // `Cls::(.*)a|b` is `(Cls::(.*)a)|(b)`, so a bare `b` matches in every class.
    $broken = '--filter="SizeHelperTest::(.*)it_is_small|it_is_large"';
    $correct = FilterArgument::for([
        'SizeHelperTest::(.*)it_is_small',
        'SizeHelperTest::(.*)it_is_large',
    ])->argument;

    expect(selects($broken, 'Tests\Unit\OtherTest::it_is_large'))->toBeTrue()
        ->and(selects($correct, 'Tests\Unit\OtherTest::it_is_large'))->toBeFalse();
});

it('factors a class prefix that carries its namespace', function (string $class): void {
    $prefix = preg_quote($class);
    $filter = FilterArgument::for([
        $prefix.'::(.*)it_is_small',
        $prefix.'::(.*)it_is_large',
    ]);

    expect($filter->argument)->toBe('--filter="'.$prefix.'::(.*)(it_is_small|it_is_large)"')
        ->and(selects($filter->argument, $class.'::it_is_large'))->toBeTrue()
        ->and(selects($filter->argument, 'Tests\Feature\SizeHelperTest::it_is_large'))->toBeFalse();
})->with([
    'a PHPUnit test' => 'Tests\Unit\SizeHelperTest',
    'a Pest file' => 'P\Tests\Unit\SizeHelperTest',
]);

it('leaves a fragment it does not recognize exactly as it found it', function (): void {
    $filter = FilterArgument::for([
        'SizeHelperTest::(.*)it_is_small',
        'something upstream started emitting',
    ]);

    expect($filter->argument)->toContain('something upstream started emitting');
});

it('de-duplicates repeated tails rather than repeating them', function (): void {
    $filter = FilterArgument::for([
        'SizeHelperTest::(.*)it_is_small',
        'SizeHelperTest::(.*)it_is_small',
    ]);

    expect($filter->argument)->toBe('--filter="SizeHelperTest::(.*)(it_is_small)"');
});

it('stays within the limit of one argument for a class with very many tests', function (string $class): void {
    $fragments = array_map(
        static fn (int $number): string => $class.'::(.*)it_renders_the_component_variant_number_'.$number,
        range(1, 3000),
    );

    $filter = FilterArgument::for($fragments);

    expect(strlen('--filter="'.implode('|', $fragments).'"'))->toBeGreaterThan(131072)
        ->and(strlen((string) $filter->argument))->toBeLessThanOrEqual(FilterArgument::BUDGET_BYTES)
        ->and($filter->widened)->toBe([$class => 3000])
        ->and(selects($filter->argument, 'Tests\Feature\Components\ComponentRenderTest::it_renders_the_component_variant_number_3000'))->toBeTrue();
})->with([
    'without a namespace' => 'ComponentRenderTest',
    'with a namespace' => preg_quote('Tests\Feature\Components\ComponentRenderTest'),
]);

it('returns a filter that compiles, since PHPUnit selects no test for any other', function (): void {
    $fragments = fragmentsOfClasses(400);
    $filter = FilterArgument::for($fragments);

    expect(compiles('--filter="'.implode('|', $fragments).'"'))->toBeFalse()
        ->and(compiles((string) $filter->argument))->toBeTrue();

    foreach ($fragments as $fragment) {
        expect(selects($filter->argument, 'Tests\Unit\\'.str_replace('(.*)', '', $fragment)))->toBeTrue();
    }
});

it('collapses as few classes as needed', function (): void {
    $fragments = fragmentsOfClasses(400);
    $filter = FilterArgument::for($fragments);

    // The last collapse taken back.
    $class = array_key_last($filter->widened);
    $tail = explode('::(.*)', $fragments[0])[1];
    $oneLess = str_replace("|{$class}::|", "|{$class}::(.*)({$tail})|", (string) $filter->argument);

    expect(count($filter->widened))->toBeLessThan(400)
        ->and($oneLess)->not->toBe($filter->argument)
        ->and(compiles($oneLess))->toBeFalse();
});

it('collapses the heaviest class first, so the fewest collapses buy the most room', function (): void {
    $fragments = ['SmallTest::(.*)it_does_one_thing'];

    for ($i = 0; $i < 4000; $i++) {
        $fragments[] = 'HugeTest::(.*)it_renders_a_very_long_test_name_number_'.$i;
    }

    $filter = FilterArgument::for($fragments);

    expect($filter->widened)->toBe(['HugeTest' => 4000])
        ->and($filter->argument)->toBe('--filter="SmallTest::(.*)(it_does_one_thing)|HugeTest::"');
});

it('leaves the filter out when not even the bare classes fit', function (): void {
    $filter = FilterArgument::for(fragmentsOfClasses(4000));

    expect($filter->argument)->toBeNull()
        ->and($filter->notice())->toContain('The whole suite runs');
});

it('says when it selects more than the covering tests, and nothing otherwise', function (): void {
    expect(FilterArgument::for(fragmentsOfClasses(400))->notice())->toContain('Whole test classes run')
        ->and(FilterArgument::for(['SizeHelperTest::(.*)it_is_small'])->notice())->toBeNull();
});

it('handles an empty selection without inventing one', function (): void {
    expect(FilterArgument::for([])->argument)->toBe('--filter=""');
});
