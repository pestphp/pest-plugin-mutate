<?php

declare(strict_types=1);

use Pest\Mutate\Mutators\String\UnwrapMbTrim;

it('unwraps the mb_trim function', function (): void {
    expect(mutateCode(UnwrapMbTrim::class, <<<'CODE'
        <?php

        $a = mb_trim('foo ');
        CODE))->toBe(<<<'CODE'
        <?php
        
        $a = 'foo ';
        CODE);
});

it('replaces an mb_trim used as a first class callable with an empty callable', function (): void {
    expect(mutateCode(UnwrapMbTrim::class, <<<'CODE'
        <?php
        
        array_map(mb_trim(...), $array);
        CODE))->toBe(<<<'CODE'
        <?php
        
        array_map(fn($value) => $value, $array);
        CODE);
});
