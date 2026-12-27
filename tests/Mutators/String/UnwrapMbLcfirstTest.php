<?php

declare(strict_types=1);

use Pest\Mutate\Mutators\String\UnwrapMbLcfirst;

it('unwraps the mb_lcfirst function', function (): void {
    expect(mutateCode(UnwrapMbLcfirst::class, <<<'CODE'
        <?php

        $a = mb_lcfirst('Foo');
        CODE))->toBe(<<<'CODE'
        <?php
        
        $a = 'Foo';
        CODE);
});
