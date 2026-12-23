<?php

declare(strict_types=1);

use App\Support\MorphMapRegistry;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Modules\IAM\Models\User;
use Modules\Media\Models\Media;

it('registers valid morph aliases', function (): void {
    $previous = Relation::morphMap();

    try {
        MorphMapRegistry::register(['probe' => User::class]);

        expect(Relation::morphMap()['probe'] ?? null)->toBe(User::class);
    } finally {
        Relation::morphMap($previous, false);
    }
});

it('rejects a class that is not an Eloquent model', function (): void {
    expect(fn () => MorphMapRegistry::register(['probe' => stdClass::class]))
        ->toThrow(InvalidArgumentException::class);
});

it('rejects an alias that already points at another class', function (): void {
    expect(fn () => MorphMapRegistry::register(['user' => Media::class]))
        ->toThrow(LogicException::class);
});

it('maps every registered alias to an Eloquent model', function (): void {
    foreach (Relation::morphMap() as $alias => $class) {
        expect($alias)->not->toBeEmpty()
            ->and(class_exists($class))->toBeTrue()
            ->and(is_subclass_of($class, Model::class))->toBeTrue();
    }
});
