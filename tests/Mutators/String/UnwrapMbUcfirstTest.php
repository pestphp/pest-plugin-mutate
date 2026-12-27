<?php

declare(strict_types=1);

use Pest\Mutate\Mutators\String\UnwrapMbUcfirst;

it('unwraps the mb_ucfirst function', function (): void {
    expect(mutateCode(UnwrapMbUcfirst::class, <<<'CODE'
        <?php

        $a = mb_ucfirst('foo');
        CODE))->toBe(<<<'CODE'
        <?php
        
        $a = 'foo';
        CODE);
});
