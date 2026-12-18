<?php

declare(strict_types=1);

use Modules\Media\Concerns\InteractsWithMedia;
use Modules\Media\Contracts\HasMedia;

covers(HasMedia::class);
covers(InteractsWithMedia::class);

describe('HasMedia contract', function (): void {
    it('is implemented by the InteractsWithMedia trait', function (): void {
        $contract = new ReflectionClass(HasMedia::class);
        $trait = new ReflectionClass(InteractsWithMedia::class);

        foreach ($contract->getMethods() as $method) {
            $name = $method->getName();

            expect($trait->hasMethod($name))->toBeTrue("Missing trait method [{$name}].")
                ->and($trait->getMethod($name)->isPublic())->toBeTrue("Trait method [{$name}] is not public.");
        }
    });

    it('does not add public trait methods outside the contract', function (): void {
        $contract = new ReflectionClass(HasMedia::class);
        $trait = new ReflectionClass(InteractsWithMedia::class);

        foreach ($trait->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $name = $method->getName();

            if ($method->getDeclaringClass()->getName() !== InteractsWithMedia::class) {
                continue;
            }

            expect($contract->hasMethod($name))
                ->toBeTrue("Public trait method [{$name}] is not declared by the contract.");
        }
    });

    it('does not keep the removed collection alias', function (): void {
        expect(method_exists(HasMedia::class, 'getMediaCollections'))->toBeFalse()
            ->and(method_exists(InteractsWithMedia::class, 'getMediaCollections'))->toBeFalse();
    });
});
