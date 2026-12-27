<?php

declare(strict_types=1);

use Pest\Mutate\Mutators\String\UnwrapMbLtrim;

it('unwraps the mb_ltrim function', function (): void {
    expect(mutateCode(UnwrapMbLtrim::class, <<<'CODE'
        <?php

        $a = mb_ltrim('foo', 'o');
        CODE))->toBe(<<<'CODE'
        <?php
        
        $a = 'foo';
        CODE);
});
