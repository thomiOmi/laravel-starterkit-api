<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Modules\Media\Support\TemporaryFiles;

covers(TemporaryFiles::class);

describe('TemporaryFiles', function (): void {
    beforeEach(function (): void {
        Storage::fake('local');
    });

    it('prunes stale temporary files and keeps fresh ones', function (): void {
        $disk = Storage::disk('local');
        $disk->makeDirectory('media-temp');
        $disk->put('media-temp/stale.bin', 'old');
        $disk->put('media-temp/fresh.bin', 'new');

        touch($disk->path('media-temp/stale.bin'), time() - 86401);
        touch($disk->path('media-temp/fresh.bin'), time());

        $path = TemporaryFiles::create('media-test');

        expect($path)->toContain('media-temp')
            ->and($disk->exists('media-temp/stale.bin'))->toBeFalse()
            ->and($disk->exists('media-temp/fresh.bin'))->toBeTrue();
    });

    it('scans the temporary directory at most once per hour', function (): void {
        $disk = Mockery::mock(Storage::disk('local'))->makePartial();
        $disk->shouldReceive('files')->once()->andReturn([]);
        Storage::set('local', $disk);

        TemporaryFiles::create('media-test');
        TemporaryFiles::create('media-test');
    });
});
