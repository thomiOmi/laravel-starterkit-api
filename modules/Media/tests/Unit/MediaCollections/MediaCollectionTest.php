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
