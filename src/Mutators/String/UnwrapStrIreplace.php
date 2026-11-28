<?php

declare(strict_types=1);

namespace Pest\Mutate\Mutators\String;

use Pest\Mutate\Mutators\Abstract\AbstractFunctionCallUnwrapMutator;
use PhpParser\Node;
use PhpParser\Node\Expr\FuncCall;

class UnwrapStrIreplace extends AbstractFunctionCallUnwrapMutator
{
    public const string SET = 'String';

    public const string DESCRIPTION = 'Unwraps `str_ireplace` calls.';

    public const string DIFF = <<<'DIFF'
        $a = str_ireplace('Hello', 'Hi', 'Hello World');  // [tl! remove]
        $a = 'Hello World';  // [tl! add]
        DIFF;

    public static function functionName(): string
    {
        return 'str_ireplace';
    }

    #[\Override]
    protected static function unwrappedArgumentIndex(): int
    {
        return 2;
    }

    #[\Override]
    public static function mutate(Node $node): Node
    {
        /** @var FuncCall $node */
        return $node->args[2]->value; // @phpstan-ignore-line
    }
}
