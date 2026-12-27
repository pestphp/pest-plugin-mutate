<?php

declare(strict_types=1);

namespace Pest\Mutate\Mutators\String;

use Pest\Mutate\Mutators\Abstract\AbstractFunctionCallUnwrapMutator;

class UnwrapMbUcfirst extends AbstractFunctionCallUnwrapMutator
{
    public const string SET = 'String';

    public const string DESCRIPTION = 'Unwraps `mb_ucfirst` calls.';

    public const string DIFF = <<<'DIFF'
        $a = mb_ucfirst('hello world');  // [tl! remove]
        $a = 'hello world';  // [tl! add]
        DIFF;

    public static function functionName(): string
    {
        return 'mb_ucfirst';
    }
}
