<?php

declare(strict_types=1);

use Pest\Mutate\Mutators\String\UnwrapTrim;
use Pest\Mutate\Support\PhpParserFactory;
use PhpParser\Node\Arg;
use PhpParser\Node\ArgPlaceholder;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\VariadicPlaceholder;

it('unwraps the trim function', function (): void {
    expect(mutateCode(UnwrapTrim::class, <<<'CODE'
        <?php

        $a = trim('foo ');
        CODE))->toBe(<<<'CODE'
        <?php
        
        $a = 'foo ';
        CODE);
});

it('replaces a trim used as a first class callable with an empty callable', function (): void {
    expect(mutateCode(UnwrapTrim::class, <<<'CODE'
        <?php
        
        array_map(trim(...), $array);
        CODE))->toBe(<<<'CODE'
        <?php
        
        array_map(fn($value) => $value, $array);
        CODE);
});

it('does not unwrap a trim partial application with an argument placeholder', function (): void {
    $call = PhpParserFactory::make()->parse(<<<'CODE'
        <?php

        trim(' x ', ?);
        CODE)[0]->expr;
    assert($call instanceof FuncCall);

    expect($call->args[0] ?? null)->toBeInstanceOf(Arg::class)
        ->and($call->args[1] ?? null)->toBeInstanceOf(ArgPlaceholder::class)
        ->and($call->isFirstClassCallable())->toBeFalse()
        ->and(UnwrapTrim::can($call))->toBeFalse();
})->skip(! class_exists(ArgPlaceholder::class), 'Requires PHP-Parser with partial function application support.');

it('does not unwrap a trim partial application with a first argument placeholder', function (): void {
    $call = PhpParserFactory::make()->parse(<<<'CODE'
        <?php

        trim(?, ' x ');
        CODE)[0]->expr;
    assert($call instanceof FuncCall);

    expect($call->args[0] ?? null)->toBeInstanceOf(ArgPlaceholder::class)
        ->and(UnwrapTrim::can($call))->toBeFalse();
})->skip(! class_exists(ArgPlaceholder::class), 'Requires PHP-Parser with partial function application support.');

it('does not unwrap a trim partial application with a variadic placeholder', function (): void {
    $call = new FuncCall(new Name('trim'), [
        new Arg(new String_(' x ')),
        new VariadicPlaceholder,
    ]);

    expect($call->args[0] ?? null)->toBeInstanceOf(Arg::class)
        ->and($call->args[1] ?? null)->toBeInstanceOf(VariadicPlaceholder::class)
        ->and($call->isFirstClassCallable())->toBeFalse()
        ->and(UnwrapTrim::can($call))->toBeFalse();
});
