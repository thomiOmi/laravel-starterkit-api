<?php

declare(strict_types=1);

use Modules\Media\Concerns\InteractsWithMedia;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Contracts\MediaCollectionDefinition;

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

        // Public only because PHP has no friend classes: collaborating classes
        // and the trait's own model hooks call these. They are internal, so
        // they must stay out of the contract and keep their @internal marker.
        $internalMethods = [
            'queuePendingMedia',
            'flushPendingMedia',
            'handleMediaAfterModelDeleted',
            'handleMediaAfterModelForceDeleted',
        ];

        foreach ($trait->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            $name = $method->getName();

            if ($method->getDeclaringClass()->getName() !== InteractsWithMedia::class) {
                continue;
            }

            if (in_array($name, $internalMethods, true)) {
                expect($contract->hasMethod($name))->toBeFalse("Internal method [{$name}] must not be declared by the contract.")
                    ->and((string) $method->getDocComment())->toContain('@internal');

                continue;
            }

            expect($contract->hasMethod($name))
                ->toBeTrue("Public trait method [{$name}] is not declared by the contract.");
        }
    });

    it('exposes only contract types from the media getters', function (): void {
        $contract = new ReflectionClass(HasMedia::class);
        $source = (string) file_get_contents((string) $contract->getFileName());
        $collectionReturn = $contract->getMethod('getMediaCollection')->getReturnType();
        $collectionsDoc = (string) $contract->getMethod('getRegisteredMediaCollections')->getDocComment();
        $conversionsDoc = (string) $contract->getMethod('getMediaConversions')->getDocComment();

        expect($collectionReturn)->toBeInstanceOf(ReflectionNamedType::class)
            ->and($collectionReturn instanceof ReflectionNamedType ? $collectionReturn->getName() : null)->toBe(MediaCollectionDefinition::class)
            ->and($collectionsDoc)->toContain('array<string, MediaCollectionDefinition>')
            ->and($conversionsDoc)->toContain('array<string, ConversionDefinition>')
            ->and($source)->not->toContain('Modules\Media\MediaCollections')
            ->and($source)->not->toContain('Modules\Media\Support\Conversions');
    });

    it('does not keep the removed collection alias', function (): void {
        expect(method_exists(HasMedia::class, 'getMediaCollections'))->toBeFalse()
            ->and(method_exists(InteractsWithMedia::class, 'getMediaCollections'))->toBeFalse();
    });
});
