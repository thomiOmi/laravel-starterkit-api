<?php

declare(strict_types=1);

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Modules\Media\Events\CollectionHasBeenCleared;
use Modules\Media\Events\ConversionHasBeenCompleted;
use Modules\Media\Events\ConversionWillStart;
use Modules\Media\Events\MediaDeleted;
use Modules\Media\Events\MediaHasBeenAdded;
use Modules\Media\Events\MediaProcessingFailed;
use Modules\Media\Events\ResponsiveImagesGenerated;

// Ordering is framework-owned and not observable while every test runs
// inside a root transaction. This guards the contract that produces it.
describe('media state events', function (): void {
    it('dispatches after the database commit', function (string $eventClass): void {
        expect(is_subclass_of($eventClass, ShouldDispatchAfterCommit::class))->toBeTrue();
    })->with([
        'collection cleared'   => [CollectionHasBeenCleared::class],
        'conversion completed' => [ConversionHasBeenCompleted::class],
        'media deleted'        => [MediaDeleted::class],
        'media added'          => [MediaHasBeenAdded::class],
        'processing failed'    => [MediaProcessingFailed::class],
        'responsive generated' => [ResponsiveImagesGenerated::class],
    ]);

    it('keeps the before-action conversion event immediate', function (): void {
        expect(new ReflectionClass(ConversionWillStart::class)->implementsInterface(ShouldDispatchAfterCommit::class))->toBeFalse();
    });
});
