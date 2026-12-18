<?php

declare(strict_types=1);

use Modules\Media\MediaCollections\MediaCollection;

covers(MediaCollection::class);

describe('MediaCollection visibility', function (): void {
    it('normalizes a case-insensitive visibility', function (): void {
        $collection = new MediaCollection('cover')->visibility('Public');

        expect($collection->visibility)->toBe('public');
    });

    it('rejects an unknown visibility instead of silently defaulting to private', function (): void {
        expect(fn (): MediaCollection => new MediaCollection('cover')->visibility('publik'))
            ->toThrow(InvalidArgumentException::class);
    });
});

describe('MediaCollection responsive images', function (): void {
    it('enables responsive images when the condition is true', function (): void {
        $collection = new MediaCollection('cover')->withResponsiveImagesIf(true);

        expect($collection->generateResponsiveImages)->toBeTrue();
    });

    it('disables responsive images when the condition is false', function (): void {
        $collection = new MediaCollection('cover')->withResponsiveImagesIf(false);

        expect($collection->generateResponsiveImages)->toBeFalse();
    });

    it('evaluates a callable condition immediately', function (): void {
        $calls = 0;
        $collection = new MediaCollection('cover')->withResponsiveImagesIf(function () use (&$calls): bool {
            $calls++;

            return true;
        });

        expect($collection->generateResponsiveImages)->toBeTrue()
            ->and($calls)->toBe(1);
    });
});
