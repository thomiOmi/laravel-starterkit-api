<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Media\Database\Factories\MediaFactory;

it('runs storage and cleanup against a real s3-compatible disk', function (): void {
    if (getenv('MEDIA_S3_INTEGRATION') !== '1' || config('filesystems.disks.s3.endpoint') === null) {
        $this->markTestSkipped('Set the AWS_* env vars and MEDIA_S3_INTEGRATION=1 to run this check.');
    }

    $prefix = 'media-integration-'.Str::lower(Str::random(8));
    config([
        'media.storage.disk'             => 's3',
        'media.storage.private_disk'     => 's3',
        'media.storage.conversions_disk' => 's3',
        'media.storage.prefix'           => $prefix,
        // S3-compatible endpoints such as RustFS use path-style addressing.
        'filesystems.disks.s3.use_path_style_endpoint' => true,
    ]);

    $disk = Storage::disk('s3');
    $owner = loginAsUser();
    $media = MediaFactory::new()->forModel($owner)->createOne(['disk' => 's3', 'conversions_disk' => 's3']);
    $original = $media->getPath() ?? '';
    throw_unless($original !== '', RuntimeException::class, 'The media path could not be resolved.');
    $conversions = $media->getConversionsDirectory();
    $orphan = $conversions.'/orphan.webp';

    $disk->put($original, 'original-bytes');
    $disk->put($conversions.'/thumb.webp', 'conversion-bytes');
    $disk->put($orphan, 'orphan-bytes');

    try {
        expect($disk->exists($original))->toBeTrue()
            ->and($disk->get($original))->toBe('original-bytes')
            ->and($disk->files($conversions))->toHaveCount(2);

        Artisan::call('media:cleanup');
        $output = Artisan::output();

        expect($output)->toContain($orphan)
            ->and($output)->not->toContain($original);
    } finally {
        $disk->deleteDirectory($prefix);
    }
});

it('keeps fresh derived cache on a real s3-compatible disk', function (): void {
    if (getenv('MEDIA_S3_INTEGRATION') !== '1' || config('filesystems.disks.s3.endpoint') === null) {
        $this->markTestSkipped('Set the AWS_* env vars and MEDIA_S3_INTEGRATION=1 to run this check.');
    }

    $prefix = 'media-integration-'.Str::lower(Str::random(8));
    config([
        'media.storage.disk'                           => 's3',
        'media.storage.private_disk'                   => 's3',
        'media.storage.conversions_disk'               => 's3',
        'media.storage.prefix'                         => $prefix,
        'filesystems.disks.s3.use_path_style_endpoint' => true,
    ]);

    $disk = Storage::disk('s3');
    $media = MediaFactory::new()->forModel(loginAsUser())->createOne(['disk' => 's3', 'conversions_disk' => 's3']);
    $derived = $media->getDerivedConversionsDirectory().'/w32-fresh.webp';
    $disk->put($derived, 'fresh');

    try {
        $exitCode = Artisan::call('media:cleanup', ['--force' => true, '--prune-derived' => true, '--prune-empty-directories' => true]);

        // S3 manages object mtimes on the server, so an expired object cannot
        // be seeded from a test. This proves the arms run and keep fresh cache.
        expect($exitCode)->toBe(0)
            ->and($disk->exists($derived))->toBeTrue();
    } finally {
        $disk->deleteDirectory($prefix);
    }
});
