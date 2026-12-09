<?php

declare(strict_types=1);

use Tests\Fixtures\Classes\SizeHelper;

mutates(SizeHelper::class);

it('has escaped mutants', function (int $size, bool $isBig) {
    $trace = getenv('PEST_DATASET_TRACE');
    if ($trace !== false && getenv('PEST_MUTATION_TESTING') !== false) {
        file_put_contents($trace, (string) $size.PHP_EOL, FILE_APPEND);
    }
    expect(SizeHelper::isBig($size))
        ->toBe($isBig);
})->with([
    'App\Small::class' => [10, false],
    'App\Big::class' => [500, true],
]);
