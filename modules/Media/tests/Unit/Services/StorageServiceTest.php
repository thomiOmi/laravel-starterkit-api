<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Modules\Media\Models\Media;
use Modules\Media\Services\MediaStorageService;

covers(MediaStorageService::class);

function storageProbeMedia(string $disk = 'public', ?string $conversionsDisk = null): Media
{
    return (new Media)->forceFill([
        'disk'             => $disk,
        'conversions_disk' => $conversionsDisk,
    ]);
}

describe('MediaStorageService', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
    });

    it('uses the original disk by default', function (): void {
        $media = storageProbeMedia('public', 'local');

        expect(resolve(MediaStorageService::class)->diskFor($media))->toBe(Storage::disk('public'));
    });

    it('uses the conversion disk for derivatives', function (): void {
        $media = storageProbeMedia('public', 'local');

        expect(resolve(MediaStorageService::class)->diskFor($media, true))->toBe(Storage::disk('local'));
    });

    it('falls back to the original disk when the conversion disk is null', function (): void {
        $media = storageProbeMedia('public');

        expect(resolve(MediaStorageService::class)->diskFor($media, true))->toBe(Storage::disk('public'));
    });

    it('checks existence on the matching disk', function (): void {
        Storage::disk('local')->put('derived/file.webp', 'content');
        $media = storageProbeMedia('public', 'local');

        expect(resolve(MediaStorageService::class)->exists($media, 'derived/file.webp', true))->toBeTrue()
            ->and(resolve(MediaStorageService::class)->exists($media, 'derived/file.webp'))->toBeFalse();
    });

    it('writes and reads a stream', function (): void {
        $media = storageProbeMedia('public');
        $service = resolve(MediaStorageService::class);

        $stream = fopen('php://temp', 'r+b');
        throw_unless(is_resource($stream), RuntimeException::class, 'Could not open a temp stream.');
        fwrite($stream, 'payload');
        rewind($stream);

        expect($service->writeStream($media, 'files/payload.txt', $stream))->toBeTrue();
        fclose($stream);

        Storage::disk('public')->assertExists('files/payload.txt');

        $read = $service->readStream($media, 'files/payload.txt');
        expect($read)->toBeResource();

        if (is_resource($read)) {
            expect(stream_get_contents($read))->toBe('payload');
            fclose($read);
        }
    });

    it('copies a file inside the same disk', function (): void {
        Storage::disk('public')->put('original.txt', 'content');
        $media = storageProbeMedia('public');

        $copied = resolve(MediaStorageService::class)->copyDerivativeFile($media, 'original.txt', $media, 'copy.txt');

        expect($copied)->toBeTrue();
        Storage::disk('public')->assertExists('copy.txt');
        expect(Storage::disk('public')->get('copy.txt'))->toBe('content');
    });

    it('copies a file across disks', function (): void {
        Storage::disk('public')->put('original.txt', 'content');
        $source = storageProbeMedia('public');
        $target = storageProbeMedia('public', 'local');

        $copied = resolve(MediaStorageService::class)->copyDerivativeFile($source, 'original.txt', $target, 'target.txt');

        expect($copied)->toBeTrue();
        Storage::disk('public')->assertExists('original.txt');
        Storage::disk('local')->assertExists('target.txt');
        expect(Storage::disk('local')->get('target.txt'))->toBe('content');
    });

    it('returns false when the source file is missing', function (): void {
        $media = storageProbeMedia('public');

        expect(resolve(MediaStorageService::class)->copyDerivativeFile($media, 'missing.txt', $media, 'copy.txt'))->toBeFalse()
            ->and(resolve(MediaStorageService::class)->readStream($media, 'missing.txt'))->toBeNull();
    });
});
