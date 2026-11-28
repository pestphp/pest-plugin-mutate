<?php

declare(strict_types=1);
use Pest\Mutate\Mutators\Array\UnwrapArrayMap;
use Pest\Mutate\Mutators\String\UnwrapChop;
use Pest\Mutate\Mutators\String\UnwrapMd5;
use Pest\Mutate\Mutators\String\UnwrapStrIreplace;
use Pest\Mutate\Mutators\String\UnwrapStrReplace;
use Pest\Mutate\Mutators\String\UnwrapTrim;
use PhpParser\Node\ArgPlaceholder;
use PhpParser\Node\Attribute;
use PhpParser\Node\Name;

it('does not unwrap expression function calls', function (): void {
    mutateCode(UnwrapChop::class, <<<'CODE'
        <?php

        $a = ($this->chop)('foo');
        CODE);
})->expectExceptionMessage('No mutation performed');

it('can not mutate non function call nodes', function (): void {
    expect(UnwrapChop::can(new Attribute(new Name('chop'))))
        ->toBeFalse();
});

it('does not unwrap calls without the argument to unwrap', function (string $mutator, string $call): void {
    mutateCode($mutator, <<<CODE
        <?php

        \$a = {$call};
        CODE);
})->with([
    'no arguments' => [UnwrapMd5::class, 'md5()'],
    'array_map first-class callable' => [UnwrapArrayMap::class, 'array_map(...)'],
    'array_map without the array' => [UnwrapArrayMap::class, 'array_map($callback)'],
    'str_replace first-class callable' => [UnwrapStrReplace::class, 'str_replace(...)'],
    'str_replace without the subject' => [UnwrapStrReplace::class, "str_replace('a', 'b')"],
    'str_ireplace first-class callable' => [UnwrapStrIreplace::class, 'str_ireplace(...)'],
])->throws(Exception::class, 'No mutation performed');

it('does not unwrap partial function application placeholders', function (): void {
    mutateCode(UnwrapTrim::class, <<<'CODE'
        <?php

        $a = trim(?, 'x');
        CODE);
})->skip(! class_exists(ArgPlaceholder::class), 'Partial function application needs nikic/php-parser 5.9')
    ->throws(Exception::class, 'No mutation performed');
