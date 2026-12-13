<?php

declare(strict_types=1);

use App\Support\Discord\Snowflake;

it('parses only well-formed snowflake strings', function (mixed $value, ?int $expected): void {
    expect(Snowflake::parse($value))->toBe($expected);
})->with([
    'valid above 2^53' => ['1449152187339276299', 1449152187339276299],
    'leading zero' => ['0144915218733927629', null],
    'too short' => ['12', null],
    'above PHP_INT_MAX' => ['9223372036854775808', null],
    'exponent' => ['1e18', null],
    'letters' => ['abc', null],
    'empty' => ['', null],
    'array' => [['1449152187339276299'], null],
    'float' => [1.5, null],
    'null' => [null, null],
    'int' => [1449152187339276299, null],
]);
