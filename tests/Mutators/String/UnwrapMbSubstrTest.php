<?php

declare(strict_types=1);

use Pest\Mutate\Mutators\String\UnwrapMbSubstr;

it('unwraps the mb_substr function', function (): void {
    expect(mutateCode(UnwrapMbSubstr::class, <<<'CODE'
        <?php

        $a = mb_substr('foo', 0, 1);
        CODE))->toBe(<<<'CODE'
        <?php
        
        $a = 'foo';
        CODE);
});
