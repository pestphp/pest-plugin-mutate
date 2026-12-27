<?php

declare(strict_types=1);

use Pest\Mutate\Mutators\String\UnwrapMbStrtolower;

it('unwraps the mb_strtolower function', function (): void {
    expect(mutateCode(UnwrapMbStrtolower::class, <<<'CODE'
        <?php

        $a = mb_strtolower('foo');
        CODE))->toBe(<<<'CODE'
        <?php
        
        $a = 'foo';
        CODE);
});
