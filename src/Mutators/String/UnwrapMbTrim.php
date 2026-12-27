<?php

declare(strict_types=1);

namespace Pest\Mutate\Mutators\String;

use Pest\Mutate\Mutators\Abstract\AbstractFunctionCallUnwrapMutator;

class UnwrapMbTrim extends AbstractFunctionCallUnwrapMutator
{
    public const string SET = 'String';

    public const string DESCRIPTION = 'Unwraps `mb_trim` calls.';

    public const string DIFF = <<<'DIFF'
        $a = mb_trim(' Hello World ');  // [tl! remove]
        $a = ' Hello World ';  // [tl! add]
        DIFF;

    public static function functionName(): string
    {
        return 'mb_trim';
    }
}
