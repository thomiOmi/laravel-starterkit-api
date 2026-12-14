<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Media\Actions\GenerateResponsiveImagesAction;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Conversions\WidthCalculator\FileSizeOptimizedWidthCalculator;
use Modules\Media\Enums\MediaVisibilityEnum;
use Modules\Media\Models\Media;
use Modules\Media\Traits\InteractsWithMedia;

covers(GenerateResponsiveImagesAction::class);
covers(FileSizeOptimizedWidthCalculator::class);

describe('media phase 5 responsive images', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        config(['media.queue_conversions_by_default' => false, 'media.responsive.widths' => [32, 64]]);
    });

    function phase5Owner(): Model&HasMedia
    {
        $owner = new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaCollections(): void
            {
                $this->addMediaCollection('gallery')->withResponsiveImages()->visibility('public');
            }

            public function registerMediaConversions(?Media $media = null): void
            {
                $this->addMediaConversion('thumb')->width(200)->withResponsiveImages();
            }
        };

        $ownerId = (string) Str::ulid();
        $owner->setAttribute('id', $ownerId);
        $owner->exists = true;

        DB::table('users')->insert([
            'id' => $ownerId,
            'name' => 'Phase5',
            'email' => 'phase5-'.uniqid().'@example.com',
            'password' => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $owner;
    }

    it('uses the file-size optimized width calculator when configured', function (): void {
        config(['media.responsive.width_calculator' => FileSizeOptimizedWidthCalculator::class]);
        $owner = phase5Owner();

        $media = $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 1000, 500))->toMediaCollection('gallery');
        $widths = array_keys($media->fresh()?->responsive_images['original'] ?? []);

        expect($widths)->toContain(700)
            ->and($widths)->toContain(490)
            ->and($widths)->toContain(343)
            ->and($widths)->not->toContain(320);
    });

    it('generates responsive siblings for a conversion and exposes them per conversion', function (): void {
        $owner = phase5Owner();
        $media = $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 400, 200))->toMediaCollection('gallery');
        $fresh = $media->fresh();

        throw_unless($fresh instanceof Media, RuntimeException::class, 'Media was not found.');

        expect(array_keys($fresh->responsive_images['thumb'] ?? []))->toBe([32, 64])
            ->and($fresh->getResponsiveImageUrls('thumb'))->toHaveKeys([32, 64])
            ->and($fresh->getSrcset('thumb'))->toContain('32w')
            ->and($fresh->getSrcset('thumb'))->toContain('64w');
    });

    it('embeds a tiny placeholder when placeholders are enabled', function (): void {
        config(['media.responsive.use_tiny_placeholders' => true]);
        $owner = phase5Owner();

        $media = $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 400, 200))->toMediaCollection('gallery');
        $entry = $media->fresh()?->responsive_images['original'][32] ?? null;

        expect($entry)->toBeArray()
            ->and($entry['placeholder'] ?? '')->toStartWith('data:image');
    });

    it('keeps private media responsive urls empty', function (): void {
        $owner = phase5Owner();
        $media = $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 400, 200))->toMediaCollection('gallery');
        $media->update(['visibility' => MediaVisibilityEnum::Private]);

        expect($media->fresh()?->getResponsiveImageUrls())->toBe([])
            ->and($media->fresh()?->getSrcset())->toBeNull();
    });
});
