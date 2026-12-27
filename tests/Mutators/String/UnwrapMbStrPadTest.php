<?php

declare(strict_types=1);

use Pest\Mutate\Mutators\String\UnwrapMbStrPad;

it('unwraps the mb_str_pad function', function (): void {
    expect(mutateCode(UnwrapMbStrPad::class, <<<'CODE'
        <?php

        $a = mb_str_pad('foo', 10, ' ');
        CODE))->toBe(<<<'CODE'
        <?php
        
        $a = 'foo';
        CODE);
});
