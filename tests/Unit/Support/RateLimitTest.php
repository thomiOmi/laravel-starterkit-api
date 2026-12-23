<?php

declare(strict_types=1);

use App\Support\RateLimit;

it('parses a configured rate limit', function (mixed $value, ?int $expected): void {
    expect(RateLimit::parse($value))->toBe($expected);
})->with([
    'integer'               => [60, 60],
    'numeric string'        => ['60', 60],
    'padded numeric string' => [' 60 ', 60],
    'empty string'          => ['', null],
    'null'                  => [null, null],
    'zero'                  => [0, null],
    'zero string'           => ['0', null],
    'negative'              => [-1, null],
    'negative string'       => ['-1', null],
    'decimal'               => ['5.5', null],
    'text'                  => ['sixty', null],
    'very large'            => ['999999999999999999999999', null],
    'boolean'               => [true, null],
    'array'                 => [[], null],
]);

it('resolves an invalid value to the default', function (): void {
    expect(RateLimit::resolve('sixty', 60))->toBe(60)
        ->and(RateLimit::resolve('45', 60))->toBe(45)
        ->and(RateLimit::resolve(null, 5))->toBe(5);
});
