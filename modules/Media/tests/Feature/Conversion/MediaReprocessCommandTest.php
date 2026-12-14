<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Console\Commands\MediaReprocessCommand;

covers(MediaReprocessCommand::class);

describe('media:reprocess', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        config(['media.queue_conversions_by_default' => false]);
    });

    it('regenerates a single named conversion', function (): void {
        $user = loginAsUser();

        $media = $user->addMedia(UploadedFile::fake()->image('photo.jpg', 100, 100))->toMediaCollection('avatars');
        $conversionPath = $media->conversionPath('thumbnail');
        $conversionDisk = $media->conversions_disk ?? $media->disk;
        Storage::disk($conversionDisk)->delete($conversionPath ?? '');

        artisanCommand($this, 'media:reprocess', ['--conversion' => 'thumbnail'])->assertSuccessful();

        Storage::disk($conversionDisk)->assertExists($conversionPath ?? '');
    });

    it('fails when the named conversion is not defined', function (): void {
        $user = loginAsUser();

        $media = $user->addMedia(UploadedFile::fake()->image('photo.jpg', 100, 100))->toMediaCollection('avatars');

        artisanCommand($this, 'media:reprocess', ['--conversion' => 'missing'])->assertFailed();

        expect($media->fresh()?->processing_status->value)->toBe('failed')
            ->and($media->fresh()?->processing_error)->toContain('Conversion [missing] is not defined');
    });
});
