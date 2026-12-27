<?php

declare(strict_types=1);

use Pest\Mutate\Mutators\String\UnwrapMbRtrim;

it('unwraps the mb_rtrim function', function (): void {
    expect(mutateCode(UnwrapMbRtrim::class, <<<'CODE'
        <?php

        $a = mb_rtrim('foo', 'f');
        CODE))->toBe(<<<'CODE'
        <?php
        
        $a = 'foo';
        CODE);
});
