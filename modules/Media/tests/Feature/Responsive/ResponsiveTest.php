<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Media\Actions\GenerateResponsiveImagesAction;
use Modules\Media\Concerns\InteractsWithMedia;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Database\Factories\MediaFactory;
use Modules\Media\Enums\MediaVisibility;
use Modules\Media\Jobs\GenerateResponsiveImagesJob;
use Modules\Media\Models\Media;
use Modules\Media\Services\ConversionService;
use Modules\Media\Services\MediaPresentationService;
use Modules\Media\Support\Conversions\Conversion;
use Modules\Media\Support\MediaManager;

covers(GenerateResponsiveImagesAction::class);

describe('Media responsive images', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        config(['media.responsive.widths' => [32, 64, 2000]]);
    });

    function responsiveOwner(): Model&HasMedia
    {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaCollections(): void
            {
                $this->addMediaCollection('gallery')->withResponsiveImages();
            }
        });

        $ownerId = (string) Str::ulid();
        $owner->setAttribute('id', $ownerId);
        $owner->exists = true;

        // The responsive flag is resolved through a fresh model lookup,
        // so the owner row must exist like InteractsWithMediaTest does.
        DB::table('users')->insert([
            'id'         => $ownerId,
            'name'       => 'Responsive',
            'email'      => 'responsive-'.uniqid().'@example.com',
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $owner;
    }

    it('decodes only the first frame of an animated source for responsive siblings', function (): void {
        config(['images.default' => 'imagick', 'media.responsive.widths' => [8]]);
        $animated = new Imagick;
        foreach (['red', 'blue'] as $color) {
            $frame = new Imagick;
            $frame->newImage(20, 20, $color);
            $frame->setImageFormat('gif');
            $frame->setImageDelay(10);
            $animated->addImage($frame->getImage());
        }
        $animated->setIteratorIndex(0);
        $gifBytes = $animated->getImagesBlob();

        $owner = responsiveOwner();
        $media = $owner->addMedia(UploadedFile::fake()->createWithContent('animated.gif', $gifBytes))
            ->toMediaCollection('gallery');

        $responsive = $media->fresh()?->responsive_images['original'] ?? [];
        $path = $responsive[8]['path'] ?? null;

        expect($path)->toBeString();
        $output = new Imagick;
        $output->readImageBlob((string) Storage::disk($media->disk)->get(is_string($path) ? $path : ''));

        expect($output->getNumberImages())->toBe(1);
    });

    it('generates capped widths and fills the responsive json', function (): void {
        $owner = responsiveOwner();

        $media = $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 100, 80))
            ->toMediaCollection('gallery');

        $responsive = $media->fresh()?->responsive_images['original'] ?? null;

        expect($responsive)->toBeArray()
            ->and(array_keys(is_array($responsive) ? $responsive : []))->toBe([32, 64]);

        foreach ([32, 64] as $width) {
            $path = is_array($responsive) ? ($responsive[$width]['path'] ?? null) : null;

            expect($path)->toBeString();
            Storage::disk($media->disk)->assertExists(is_string($path) ? $path : '');
        }
    });

    it('stores a distinct file for each responsive width', function (): void {
        $owner = responsiveOwner();

        $media = $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 100, 80))
            ->toMediaCollection('gallery');

        $responsive = $media->fresh()->responsive_images['original'] ?? [];

        $paths = array_map(static fn (array $entry): string => $entry['path'], array_values($responsive));

        expect($paths)->toHaveCount(2)
            ->and(array_unique($paths))->toHaveCount(2);

        foreach ($paths as $path) {
            Storage::disk($media->disk)->assertExists($path);
        }
    });

    it('reads originals from the source disk and writes responsive files to the conversion disk', function (): void {
        Storage::fake('attachments');
        $owner = responsiveOwner();
        $media = MediaFactory::new()->forModel($owner, 'gallery')->createOne([
            'mime_type'        => 'image/jpeg',
            'conversions_disk' => 'attachments',
        ]);
        Storage::disk('public')->put($media->getPath() ?? '', (string) UploadedFile::fake()->image('source.jpg', 100, 80)->getContent());

        resolve(GenerateResponsiveImagesAction::class)->handle($media);

        $responsive = $media->fresh()?->responsive_images['original'] ?? null;
        $path = is_array($responsive) ? ($responsive[32]['path'] ?? null) : null;

        expect($path)->toBeString()
            ->and(Storage::disk('attachments')->exists(is_string($path) ? $path : ''))->toBeTrue()
            ->and(Storage::disk('public')->exists(is_string($path) ? $path : ''))->toBeFalse();
    });

    it('stays empty when the collection did not opt in', function (): void {
        $user = loginAsUser();

        $media = $user->addMedia(UploadedFile::fake()->image('photo.jpg', 100, 80))
            ->toMediaCollection('default');

        expect($media->fresh()?->responsive_images)->toBe([]);
    });

    it('builds a sorted srcset for public media', function (): void {
        $owner = responsiveOwner();

        $media = $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 100, 80))
            ->toMediaCollection('gallery');

        $media->forceFill(['visibility' => MediaVisibility::Public])->save();

        $srcset = resolve(MediaPresentationService::class)->srcset($media->fresh() ?? $media);

        expect($srcset)->toBeString()
            ->and($srcset ?? '')->toContain('32w')
            ->and($srcset ?? '')->toContain('64w');
    });

    it('returns null srcset for private media', function (): void {
        $owner = responsiveOwner();

        $media = $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 100, 80))
            ->toMediaCollection('gallery');

        expect(resolve(MediaPresentationService::class)->srcset($media->fresh() ?? $media))->toBeNull();
    });

    it('dispatches the job instead of generating inline when queued', function (): void {
        config(['media.queue.conversions_by_default' => true]);
        Bus::fake([GenerateResponsiveImagesJob::class]);

        $owner = responsiveOwner();

        $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 100, 80))
            ->toMediaCollection('gallery');

        $queuedMedia = Media::query()->where('collection_name', 'gallery')->sole();

        Bus::assertDispatched(fn (GenerateResponsiveImagesJob $job): bool => $job->mediaId === $queuedMedia->id);
    });

    it('generates responsive images when the queued job runs', function (): void {
        $owner = responsiveOwner();

        $media = MediaFactory::new()->forModel($owner, 'gallery')->createOne(['mime_type' => 'image/jpeg']);
        Storage::disk('public')->put($media->getPath() ?? '', (string) UploadedFile::fake()->image('seed.jpg', 100, 80)->getContent());

        new GenerateResponsiveImagesJob((string) $media->id)->handle(resolve(GenerateResponsiveImagesAction::class), resolve(ConversionService::class));

        $processedMedia = $media->fresh();
        throw_unless($processedMedia instanceof Media, RuntimeException::class, 'Processed media was not found.');

        expect($processedMedia->responsive_images)->not->toBe([]);
    });

    it('marks queued processing as failed when the source file is missing', function (): void {
        $owner = responsiveOwner();
        $media = MediaFactory::new()->forModel($owner, 'gallery')->createOne(['mime_type' => 'image/jpeg']);

        expect(function () use ($media): void {
            new GenerateResponsiveImagesJob((string) $media->id)->handle(resolve(GenerateResponsiveImagesAction::class), resolve(ConversionService::class));
        })
            ->toThrow(RuntimeException::class);
    });

    it('keeps entries written by a parallel responsive job', function (): void {
        $media = MediaFactory::new()->public()->createOne([
            'mime_type'             => 'image/jpeg',
            'generated_conversions' => ['thumb' => true],
        ]);

        Storage::disk($media->disk)->put(
            $media->getPath() ?? '',
            (string) UploadedFile::fake()->image('source.jpg', 400, 200)->getContent(),
        );

        $conversion = new Conversion('thumb');
        $conversion->format('png');

        $conversionDisk = $media->conversions_disk ?? $media->disk;
        $stem = pathinfo(resolve(MediaManager::class)->fileNamer()->conversionFileName($media->file_name, $conversion), PATHINFO_FILENAME);
        Storage::disk($conversionDisk)->put(
            $media->getConversionsDirectory().'/'.$stem.'.png',
            (string) UploadedFile::fake()->image('conversion.png', 200, 100)->getContent(),
        );

        // Two workers load the same row before either writes, like two
        // queued jobs (original and one conversion) running in parallel.
        $firstWorker = Media::query()->findOrFail($media->id);
        $secondWorker = Media::query()->findOrFail($media->id);

        resolve(GenerateResponsiveImagesAction::class)->handle($firstWorker);
        resolve(GenerateResponsiveImagesAction::class)->handle($secondWorker, $conversion);

        $fresh = Media::query()->findOrFail($media->id);

        expect($fresh->responsive_images)->toHaveKey('original')
            ->and($fresh->responsive_images)->toHaveKey('thumb');
    });

    it('ignores responsive results from a replaced media version', function (): void {
        $owner = responsiveOwner();
        $media = $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 100, 80))->toMediaCollection('gallery');

        $stale = Media::query()->findOrFail($media->id);

        $media->forceFill([
            'file_name'         => 'replacement.jpg',
            'responsive_images' => (object) [],
        ])->save();

        resolve(GenerateResponsiveImagesAction::class)->handle($stale);

        expect($media->fresh()?->responsive_images)->toBe([]);
    });
});
