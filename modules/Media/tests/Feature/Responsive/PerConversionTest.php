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
use Modules\Media\Concerns\InteractsWithMedia;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Database\Factories\MediaFactory;
use Modules\Media\Enums\MediaVisibility;
use Modules\Media\Models\Media;
use Modules\Media\Services\MediaPresentationService;
use Modules\Media\Support\Conversions\Conversion;
use Modules\Media\Support\Conversions\WidthCalculator\FileSizeOptimizedWidthCalculator;
use Modules\Media\Support\MediaManager;
use Modules\Media\Support\Placeholders\DominantColorPlaceholder;
use Modules\Media\Tests\Feature\Support\AlwaysPlaceholderGeneratorFake;

covers(GenerateResponsiveImagesAction::class);
covers(FileSizeOptimizedWidthCalculator::class);

describe('media phase 5 responsive images', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        config(['media.queue.conversions_by_default' => false, 'media.responsive.widths' => [32, 64]]);
    });

    function phase5Owner(): Model&HasMedia
    {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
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
        });

        $ownerId = (string) Str::ulid();
        $owner->setAttribute('id', $ownerId);
        $owner->exists = true;

        DB::table('users')->insert([
            'id'         => $ownerId,
            'name'       => 'Phase5',
            'email'      => 'phase5-'.uniqid().'@example.com',
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $owner;
    }

    it('uses the file-size optimized width calculator when configured', function (): void {
        config(['media.responsive.generator' => FileSizeOptimizedWidthCalculator::class]);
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
            ->and(resolve(MediaPresentationService::class)->responsiveUrls($fresh, 'thumb'))->toHaveKeys([32, 64])
            ->and(resolve(MediaPresentationService::class)->srcset($fresh, 'thumb'))->toContain('32w')
            ->and(resolve(MediaPresentationService::class)->srcset($fresh, 'thumb'))->toContain('64w');
    });

    it('embeds a tiny placeholder when placeholders are enabled', function (): void {
        config(['media.placeholder.enabled' => true]);
        $owner = phase5Owner();

        $media = $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 400, 200))->toMediaCollection('gallery');
        $entry = $media->fresh()?->responsive_images['original'][32] ?? null;

        expect($entry)->toBeArray()
            ->and($entry['placeholder'] ?? '')->toStartWith('data:image')
            ->and(resolve(MediaPresentationService::class)->placeholder($media->fresh() ?? $media))->toStartWith('data:image');
    });

    it('does not generate placeholders by default', function (): void {
        $owner = phase5Owner();

        $media = $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 400, 200))->toMediaCollection('gallery');
        $entry = $media->fresh()?->responsive_images['original'][32] ?? null;

        expect($entry)->toBeArray()
            ->and($entry)->not->toHaveKey('placeholder')
            ->and(resolve(MediaPresentationService::class)->placeholder($media->fresh() ?? $media))->toBeNull();
    });

    it('uses a custom placeholder generator from config', function (): void {
        config([
            'media.placeholder.enabled'   => true,
            'media.placeholder.generator' => AlwaysPlaceholderGeneratorFake::class,
        ]);
        $owner = phase5Owner();

        $media = $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 400, 200))->toMediaCollection('gallery');
        $fresh = $media->fresh() ?? $media;

        expect(resolve(MediaPresentationService::class)->placeholder($fresh))->toBe('data:image/png;base64,ZmFrZQ==')
            ->and(resolve(MediaPresentationService::class)->placeholderColor($fresh))->toBe('#112233');
    });

    it('supports the dominant color placeholder strategy', function (): void {
        config([
            'media.placeholder.enabled'   => true,
            'media.placeholder.generator' => DominantColorPlaceholder::class,
        ]);
        $owner = phase5Owner();

        $media = $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 400, 200))->toMediaCollection('gallery');

        expect(resolve(MediaPresentationService::class)->placeholderColor($media->fresh() ?? $media))->toBeString();
    });

    it('generates placeholders for conversion targets too', function (): void {
        config(['media.placeholder.enabled' => true]);
        $owner = phase5Owner();

        $media = $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 400, 200))->toMediaCollection('gallery');

        expect($media->fresh()?->responsive_images['thumb'][32]['placeholder'] ?? '')->toStartWith('data:image');
    });

    it('uses the conversion format for its responsive siblings', function (): void {
        $media = MediaFactory::new()->public()->createOne([
            'generated_conversions' => ['thumb' => true],
        ]);
        $conversion = new Conversion('thumb');
        $conversion->format('png')->quality(90)->withResponsiveImages();

        $conversionDisk = $media->conversions_disk ?? $media->disk;
        $stem = pathinfo(resolve(MediaManager::class)->fileNamer()->conversionFileName($media->file_name, $conversion), PATHINFO_FILENAME);
        Storage::disk($conversionDisk)->put(
            $media->getConversionsDirectory().'/'.$stem.'.png',
            (string) UploadedFile::fake()->image('seed.png', 300, 150)->getContent(),
        );

        resolve(GenerateResponsiveImagesAction::class)->handle($media, $conversion);

        $siblingPath = $media->fresh()?->responsive_images['thumb'][32]['path'] ?? null;
        throw_unless(is_string($siblingPath), RuntimeException::class, 'Responsive sibling was not generated.');

        expect($siblingPath)->toEndWith('.png')
            ->and(Storage::disk($conversionDisk)->get($siblingPath))->toStartWith("\x89PNG");
    });

    it('keeps animation in responsive siblings of an animated conversion', function (): void {
        config(['images.default' => 'imagick']);
        $animated = new Imagick;
        foreach (['red', 'blue'] as $color) {
            $frame = new Imagick;
            $frame->newImage(100, 100, $color);
            $frame->setImageFormat('gif');
            $frame->setImageDelay(10);
            $animated->addImage($frame->getImage());
        }
        $animated->setIteratorIndex(0);

        $media = MediaFactory::new()->public()->createOne([
            'generated_conversions' => ['thumb' => true],
        ]);
        $conversion = new Conversion('thumb');
        $conversion->format('gif')->allowAnimated()->withResponsiveImages();

        $conversionDisk = $media->conversions_disk ?? $media->disk;
        $stem = pathinfo(resolve(MediaManager::class)->fileNamer()->conversionFileName($media->file_name, $conversion), PATHINFO_FILENAME);
        Storage::disk($conversionDisk)->put(
            $media->getConversionsDirectory().'/'.$stem.'.gif',
            $animated->getImagesBlob(),
        );

        resolve(GenerateResponsiveImagesAction::class)->handle($media, $conversion);

        $siblingPath = $media->fresh()?->responsive_images['thumb'][32]['path'] ?? null;
        throw_unless(is_string($siblingPath), RuntimeException::class, 'Animated responsive sibling was not generated.');

        $output = new Imagick;
        $output->readImageBlob((string) Storage::disk($conversionDisk)->get($siblingPath));

        expect($output->getNumberImages())->toBe(2);
    });

    it('keeps private media responsive urls empty', function (): void {
        $owner = phase5Owner();
        $media = $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 400, 200))->toMediaCollection('gallery');
        $media->forceFill(['visibility' => MediaVisibility::Private])->save();

        $fresh = $media->fresh() ?? $media;

        expect(resolve(MediaPresentationService::class)->responsiveUrls($fresh))->toBeEmpty()
            ->and(resolve(MediaPresentationService::class)->srcset($fresh))->toBeNull();
    });
});
