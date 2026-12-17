<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\FilesystemAdapter;
use Modules\Media\Database\Factories\MediaFactory;
use Modules\Media\Models\Media;
use Modules\Media\Services\ConversionService;
use Modules\Media\Support\Conversions\Conversion;
use Modules\Media\Support\FileNamer\MediaFileNamer;

describe('Media conversions', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        ensurePermissionExists(PermissionEnum::MediaCreate->value);
    });

    it('generates conversions synchronously on upload when queue is false', function (): void {
        config(['media.queue.conversions_by_default' => false]);

        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $response = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->image('photo.jpg', 100, 100),
            'collection_name' => 'avatars',
        ]);

        assertSuccessResponse($response, 201);

        $media = Media::query()->firstOrFail();
        $flags = is_array($media->generated_conversions) ? $media->generated_conversions : [];
        expect(collect($flags)->filter(fn ($generated): bool => (bool) $generated)->count())->toBe(2)
            ->and($media->hasGeneratedConversion('thumbnail'))->toBeTrue();

        $conversionPath = $media->conversionPath('thumbnail');
        expect($conversionPath)->toBeString()
            ->and(Storage::disk('public')->exists($conversionPath ?? ''))->toBeTrue()
            ->and($media->getUrl('thumbnail'))->toBe(Storage::disk('public')->url($conversionPath ?? ''));
    });

    it('returns null url for missing conversion', function (): void {
        $user = loginAsUser();
        $media = MediaFactory::new()->forModel($user)->createOne();

        expect($media->getUrl('missing'))->toBeNull()
            ->and($media->hasGeneratedConversion('missing'))->toBeFalse();
    });

    it('returns the first available conversion and falls back to the original', function (): void {
        $user = loginAsUser();
        $media = MediaFactory::new()->forModel($user)->public()->createOne([
            'generated_conversions' => ['thumbnail' => true, 'medium' => false],
        ]);

        $stem = pathinfo(resolve(MediaFileNamer::class)->conversionFileName($media->file_name, new Conversion('thumbnail')), PATHINFO_FILENAME);
        Storage::disk($media->disk)->put($media->getConversionsDirectory().'/'.$stem.'.webp', 'conversion');

        expect($media->getAvailableUrl(['medium', 'thumbnail']))->toBe($media->getUrl('thumbnail'))
            ->and($media->getAvailableUrl(['missing']))->toBe($media->getUrl());
    });

    it('resolves the absolute path on a local disk', function (): void {
        $media = MediaFactory::new()->public()->createOne();
        Storage::disk('public')->put($media->getPath() ?? '', 'body');

        expect($media->getAbsolutePath())->toBe(Storage::disk('public')->path((string) $media->getPath()));
    });

    it('rejects an absolute path for a remote disk', function (): void {
        $disk = Mockery::mock(Storage::disk('public'));
        $disk->shouldReceive('getAdapter')->andReturn(Mockery::mock(FilesystemAdapter::class));
        Storage::set('remote', $disk);

        $media = MediaFactory::new()->public()->createOne(['disk' => 'remote']);

        expect(fn (): string => $media->getAbsolutePath())->toThrow(RuntimeException::class, 'no local filesystem path');
    });

    it('marks the named conversion generated after regeneration', function (): void {
        config(['media.queue.conversions_by_default' => false]);

        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->image('photo.jpg', 100, 100),
            'collection_name' => 'avatars',
        ])->assertCreated();

        $media = Media::query()->firstOrFail();
        $originalPath = $media->conversionPath('thumbnail');

        expect($originalPath)->toBeString()
            ->and($media->hasGeneratedConversion('thumbnail'))->toBeTrue();

        $media->forceFill(['sha256' => str_repeat('a', 64)])->save();
        $media->markAsConversionNotGenerated('thumbnail');

        expect($media->hasGeneratedConversion('thumbnail'))->toBeFalse();

        $generated = resolve(ConversionService::class)->generateOne(
            $media,
            new Conversion('thumbnail')
                ->width(32)
                ->height(32)
                ->fit('cover')
                ->format('webp')
                ->quality(80)
        );

        expect($generated)->toBeTrue()
            ->and($media->fresh()?->hasGeneratedConversion('thumbnail'))->toBeTrue()
            ->and($media->conversionPath('thumbnail'))->toBe($originalPath);
    });

    it('rejects an unknown fit in named conversion config', function (): void {
        expect(fn (): Conversion => new Conversion('bad')->fit('stretch'))
            ->toThrow(InvalidArgumentException::class, 'Fit must be one of: contain, cover, fill.');
    });
});
