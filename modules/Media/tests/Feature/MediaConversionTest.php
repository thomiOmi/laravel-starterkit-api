<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Database\Factories\MediaFactory;
use Modules\Media\Models\Media;
use Modules\Media\Services\MediaConversionService;

describe('Media conversions', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        ensurePermissionExists(PermissionEnum::MediaCreate->value);
    });

    it('generates conversions synchronously on upload when queue is false', function (): void {
        config(['media.queue' => false]);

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
            ->and($media->url('thumbnail'))->toBe(Storage::disk('public')->url($conversionPath ?? ''));
    });

    it('returns null url for missing conversion', function (): void {
        $user = loginAsUser();
        $media = MediaFactory::new()->forModel($user)->createOne();

        expect($media->url('missing'))->toBeNull()
            ->and($media->hasGeneratedConversion('missing'))->toBeFalse();
    });

    it('marks the named conversion generated after regeneration', function (): void {
        config(['media.queue' => false]);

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

        $media->update(['sha256' => str_repeat('a', 64)]);
        $media->markAsConversionNotGenerated('thumbnail');

        expect($media->hasGeneratedConversion('thumbnail'))->toBeFalse();

        $generated = resolve(MediaConversionService::class)->generateOne($media, 'thumbnail', [
            'width' => 32,
            'height' => 32,
            'fit' => 'cover',
            'format' => 'webp',
            'quality' => 80,
        ]);

        expect($generated)->toBeTrue()
            ->and($media->fresh()?->hasGeneratedConversion('thumbnail'))->toBeTrue()
            ->and($media->conversionPath('thumbnail'))->toBe($originalPath);
    });

    it('rejects an unknown fit in named conversion config', function (): void {
        config(['media.queue' => false]);

        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->image('photo.jpg', 100, 100),
            'collection_name' => 'avatars',
        ])->assertCreated();

        $media = Media::query()->firstOrFail();

        expect(fn () => resolve(MediaConversionService::class)->generateOne($media, 'bad', [
            'width' => 32,
            'height' => 32,
            'fit' => 'stretch',
            'format' => 'webp',
            'quality' => 80,
        ]))->toThrow(InvalidArgumentException::class, 'Fit must be one of: contain, cover, fill.');
    });
});
