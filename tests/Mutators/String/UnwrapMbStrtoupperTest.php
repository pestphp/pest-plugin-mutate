<?php

declare(strict_types=1);

use Pest\Mutate\Mutators\String\UnwrapMbStrtoupper;

it('unwraps the mb_strtoupper function', function (): void {
    expect(mutateCode(UnwrapMbStrtoupper::class, <<<'CODE'
        <?php

        $a = mb_strtoupper('foo');
        CODE))->toBe(<<<'CODE'
        <?php
        
        $a = 'foo';
        CODE);
});
