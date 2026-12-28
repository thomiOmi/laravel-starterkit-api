<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Intervention\Image\Drivers\Gd\Driver;
use Intervention\Image\ImageManager;
use Modules\Media\Concerns\InteractsWithMedia;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Database\Factories\MediaFactory;
use Modules\Media\Events\ConversionHasBeenCompleted;
use Modules\Media\Exceptions\MediaConversionDefinitionRejected;
use Modules\Media\Jobs\GenerateConversionJob;
use Modules\Media\Models\Media;
use Modules\Media\Services\ConversionService;
use Modules\Media\Support\Conversions\Conversion;
use Modules\Media\Tests\Feature\Support\CustomConversionDefinitionFake;
use Modules\Media\Tests\Feature\Support\CustomGenerateConversionJob;
use Modules\Media\Tests\Feature\Support\MutatingImageGeneratorFake;

covers(ConversionService::class);

describe('media phase 4 conversion engine', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        config(['media.queue.conversions_by_default' => false]);
    });

    function phase4Owner(): Model&HasMedia
    {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaCollections(): void
            {
                $this->addMediaCollection('gallery');
            }

            public function registerMediaConversions(?Media $media = null): void
            {
                $this->addMediaConversion('thumb')
                    ->width(32)
                    ->height(32)
                    ->fit('cover')
                    ->grayscale()
                    ->sharpen(10);

                $this->addMediaConversion('original')
                    ->width(48)
                    ->keepOriginalImageFormat();

                $this->addMediaConversion('animated')
                    ->width(16)
                    ->format('gif')
                    ->allowAnimated()
                    ->performOnCollections('gallery');
            }
        });

        $ownerId = (string) Str::ulid();
        $owner->setAttribute('id', $ownerId);
        $owner->exists = true;

        DB::table('users')->insert([
            'id'         => $ownerId,
            'name'       => 'Phase4',
            'email'      => 'phase4-'.uniqid().'@example.com',
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $owner;
    }

    function phase4RealAnimatedGif(): string
    {
        $source = (string) file_get_contents(__DIR__.'/AnimatedImageTest.php');
        $start = strpos($source, '$base64 = \'');
        $valueStart = $start === false ? false : strpos($source, "'", $start);
        $valueEnd = $valueStart === false ? false : strpos($source, "'", $valueStart + 1);

        $decoded = base64_decode(
            $valueStart === false || $valueEnd === false ? '' : substr($source, $valueStart + 1, $valueEnd - $valueStart - 1),
            true,
        );
        throw_unless(is_string($decoded), RuntimeException::class, 'Animated GIF fixture could not be decoded.');

        return $decoded;
    }

    it('applies the recorded manipulation pipeline and keep-original format', function (): void {
        $owner = phase4Owner();
        $media = $owner->addMedia(UploadedFile::fake()->image('photo.png', 100, 80))->toMediaCollection('gallery');

        expect($media->hasGeneratedConversion('thumb'))->toBeTrue()
            ->and($media->hasGeneratedConversion('original'))->toBeTrue();

        $manager = new ImageManager(new Driver);
        $thumbPath = $media->conversionPath('thumb');
        $thumb = $manager->decodePath(Storage::disk($media->disk)->path($thumbPath ?? ''));

        $thumbBytes = Storage::disk($media->disk)->get($thumbPath ?? '');
        throw_unless(is_string($thumbBytes), RuntimeException::class, 'Thumb file bytes were not readable.');

        $gd = imagecreatefromstring($thumbBytes);
        throw_unless($gd instanceof GdImage, RuntimeException::class, 'Thumb is not a decodable image.');

        $colorIndex = imagecolorat($gd, 5, 5);
        throw_unless(is_int($colorIndex), RuntimeException::class, 'Thumb pixel could not be read.');

        $rgb = imagecolorsforindex($gd, $colorIndex);

        expect($thumb->width())->toBe(32)
            ->and(abs($rgb['red'] - $rgb['green']))->toBeLessThanOrEqual(2)
            ->and(abs($rgb['green'] - $rgb['blue']))->toBeLessThanOrEqual(2)
            ->and($media->conversionPath('original'))->toEndWith('.png');
    });

    it('preserves animated gif frames only when the conversion allows animation', function (): void {
        $owner = phase4Owner();
        $media = $owner->addMedia(UploadedFile::fake()->createWithContent('anim.gif', phase4RealAnimatedGif()))
            ->toMediaCollection('gallery');

        expect($media->hasGeneratedConversion('thumb'))->toBeFalse()
            ->and($media->hasGeneratedConversion('animated'))->toBeTrue();

        $manager = new ImageManager(new Driver);
        $animatedPath = $media->conversionPath('animated');
        $decoded = $manager->decodePath(Storage::disk($media->disk)->path($animatedPath ?? ''));

        expect($decoded->count())->toBeGreaterThan(1);
    });

    it('rejects a conversion definition that is not the concrete class', function (): void {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaCollections(): void
            {
                $this->addMediaCollection('gallery');
            }

            /**
             * @return array<string, CustomConversionDefinitionFake>
             */
            public function getMediaConversions(?Media $media = null): array
            {
                return ['custom' => new CustomConversionDefinitionFake];
            }
        });
        $owner->setAttribute('id', (string) Str::ulid());
        $owner->exists = true;

        $media = MediaFactory::new()->forModel($owner, 'gallery')->createOne();

        expect(fn (): array => resolve(ConversionService::class)->generate($media))
            ->toThrow(RuntimeException::class, 'The conversion definition [custom] must be an instance of');
    });

    it('keeps a stored upload when conversion dispatch rejects a custom definition', function (): void {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaCollections(): void
            {
                $this->addMediaCollection('gallery');
            }

            /**
             * @return array<string, CustomConversionDefinitionFake>
             */
            public function getMediaConversions(?Media $media = null): array
            {
                return ['custom' => new CustomConversionDefinitionFake];
            }
        });
        $ownerId = (string) Str::ulid();
        $owner->setAttribute('id', $ownerId);
        $owner->exists = true;
        DB::table('users')->insert([
            'id'         => $ownerId,
            'name'       => 'Custom',
            'email'      => 'custom-'.uniqid().'@example.com',
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $media = $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 20, 20))->toMediaCollection('gallery');

        expect($media->exists)->toBeTrue()
            ->and(Media::query()->whereKey($media->id)->exists())->toBeTrue();
    });

    it('fails when the source cannot be copied completely', function (): void {
        $owner = phase4Owner();
        $media = MediaFactory::new()->forModel($owner)->createOne(['mime_type' => 'image/jpeg']);
        Storage::disk($media->disk)->put($media->getPath() ?? '', '0123456789');

        $disk = Mockery::mock(Storage::disk('public'))->makePartial();
        $disk->shouldReceive('size')->andReturn(100);
        Storage::set('public', $disk);

        expect(fn (): array => resolve(ConversionService::class)->generate($media))
            ->toThrow(RuntimeException::class, 'Media file could not be read completely.')
            ->and(Storage::disk('local')->allFiles('media-temp'))->toBeEmpty();
    });

    it('records a rejected custom definition instead of releasing the job for a retry', function (): void {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaCollections(): void
            {
                $this->addMediaCollection('gallery');
            }

            /**
             * @return array<string, CustomConversionDefinitionFake>
             */
            public function getMediaConversions(?Media $media = null): array
            {
                return ['custom' => new CustomConversionDefinitionFake];
            }
        });
        $ownerId = (string) Str::ulid();
        $owner->setAttribute('id', $ownerId);
        $owner->exists = true;
        DB::table('users')->insert([
            'id'         => $ownerId,
            'name'       => 'Custom',
            'email'      => 'custom-job-'.uniqid().'@example.com',
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $media = MediaFactory::new()->forModel($owner, 'gallery')->createOne();

        expect(function () use ($media): void {
            new GenerateConversionJob((string) $media->id, 'custom')->handle(resolve(ConversionService::class));
        })->not->toThrow(MediaConversionDefinitionRejected::class);
    });

    it('isolates the shared source copy between definitions in one batch', function (): void {
        config(['media.image_generators' => [MutatingImageGeneratorFake::class]]);
        MutatingImageGeneratorFake::$seen = [];
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaCollections(): void
            {
                $this->addMediaCollection('default');
            }

            public function registerMediaConversions(?Media $media = null): void
            {
                $this->addMediaConversion('first')->performOnCollections('default');
                $this->addMediaConversion('second')->performOnCollections('default');
            }
        });
        $owner->setAttribute('id', (string) Str::ulid());

        $media = MediaFactory::new()->forModel($owner)->createOne(['mime_type' => 'image/jpeg']);
        Storage::disk($media->disk)->put($media->getPath() ?? '', (string) UploadedFile::fake()->image('photo.jpg', 20, 20)->getContent());

        resolve(ConversionService::class)->generate($media);

        $seen = MutatingImageGeneratorFake::$seen;

        // Both definitions must have received identical, unmutated contents.
        expect($seen)->toHaveCount(2)
            ->and(array_unique($seen))->toHaveCount(1);
    });

    it('honours an explicit queued mode against the sync default', function (): void {
        Bus::fake([GenerateConversionJob::class]);

        $queuedOwner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaConversions(?Media $media = null): void
            {
                $this->addMediaConversion('thumb')->width(32)->queued();
            }
        });
        $queuedOwnerId = (string) Str::ulid();
        $queuedOwner->setAttribute('id', $queuedOwnerId);
        $queuedOwner->exists = true;
        DB::table('users')->insert([
            'id'         => $queuedOwnerId,
            'name'       => 'Queued',
            'email'      => 'queued-'.uniqid().'@example.com',
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $media = $queuedOwner->addMedia(UploadedFile::fake()->image('photo.jpg', 40, 40))->toMediaCollection('default');

        Bus::assertDispatched(fn (GenerateConversionJob $job): bool => $job->mediaId === (string) $media->id
            && $job->conversionName === 'thumb');
        expect($media->fresh()?->hasGeneratedConversion('thumb'))->toBeFalse();
    });

    it('runs deferred conversions after the response', function (): void {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaConversions(?Media $media = null): void
            {
                $this->addMediaConversion('thumb')->width(32)->deferred();
            }
        });
        $ownerId = (string) Str::ulid();
        $owner->setAttribute('id', $ownerId);
        $owner->exists = true;
        DB::table('users')->insert([
            'id'         => $ownerId,
            'name'       => 'Deferred',
            'email'      => 'deferred-'.uniqid().'@example.com',
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        Route::post('/phase4-deferred-upload', function () use ($owner) {
            $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 40, 40))->toMediaCollection('default');

            return response()->json(['ok' => true]);
        });

        $this->postJson('/phase4-deferred-upload')->assertOk();

        $media = Media::query()->where('model_id', $ownerId)->sole();
        expect($media->hasGeneratedConversion('thumb'))->toBeTrue()
            ->and(Storage::disk($media->disk)->exists($media->conversionPath('thumb') ?? ''))->toBeTrue();
    });

    it('supports model-instance conversion definitions when the owner opts in', function (): void {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function usesModelInstanceForMediaConversions(): bool
            {
                return true;
            }

            public function registerMediaConversions(?Media $media = null): void
            {
                $name = $this->getAttribute('name');
                $name = is_string($name) ? $name : '';
                $this->addMediaConversion('thumb')->width(strlen($name) ?: 32);
            }
        });
        $ownerId = (string) Str::ulid();
        $owner->setAttribute('id', $ownerId);
        $owner->setAttribute('name', 'AlphaBeta');
        $owner->exists = true;
        DB::table('users')->insert([
            'id'         => $ownerId,
            'name'       => 'AlphaBeta',
            'email'      => 'instance-'.uniqid().'@example.com',
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $media = $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 100, 100))->toMediaCollection('default');
        $path = $media->conversionPath('thumb');

        $manager = new ImageManager(new Driver);
        $decoded = $manager->decodePath(Storage::disk($media->disk)->path($path ?? ''));

        expect($decoded->width())->toBe(9);
    });

    it('serves the expanded modifier vocabulary and rejects unknown modifiers', function (): void {
        $owner = loginAsUser();
        $media = $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 100, 80))->toMediaCollection('avatars');

        $response = $this->getJson("/api/v1/media/{$media->id}/s/w_40,grayscale,sharpen_10");
        $response->assertOk();

        expect($response->headers->get('Content-Type'))->toContain('image/webp');

        $this->getJson("/api/v1/media/{$media->id}/s/w_40,unknownop_1")->assertUnprocessable();
    });

    it('uses a custom conversion job from config', function (): void {
        config([
            'media.queue.conversions_by_default' => true,
            'media.jobs.generate_conversion'     => CustomGenerateConversionJob::class,
        ]);
        Bus::fake();

        $owner = loginAsUser();
        $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 40, 40))->toMediaCollection('avatars');

        Bus::assertDispatched(CustomGenerateConversionJob::class);
    });

    it('serves a single frame for static modifiers of animated gifs', function (): void {
        $owner = loginAsUser();
        $media = $owner->addMedia(UploadedFile::fake()->createWithContent('anim.gif', phase4RealAnimatedGif()))
            ->toMediaCollection('avatars');

        $response = $this->getJson("/api/v1/media/{$media->id}/s/w_16");
        $response->assertOk();

        $manager = new ImageManager(new Driver);
        $decoded = $manager->decodeBinary((string) $response->streamedContent());

        expect($decoded->count())->toBe(1);
    });

    it('ignores a conversion result from a replaced media version', function (): void {
        $owner = phase4Owner();
        $media = $owner->addMedia(UploadedFile::fake()->image('photo.png', 100, 80))->toMediaCollection('gallery');

        $stale = Media::query()->findOrFail($media->id);
        $staleVersion = (string) $stale->file_name;

        $media->forceFill([
            'file_name'             => 'replacement.png',
            'generated_conversions' => (object) [],
        ])->save();

        Event::fake([ConversionHasBeenCompleted::class]);

        $service = resolve(ConversionService::class);
        $definition = $service->definitionsFor($stale)['thumb'] ?? null;
        throw_unless($definition instanceof Conversion, RuntimeException::class, 'Thumb conversion was not defined.');

        expect($service->generateOne($stale, $definition, $staleVersion))->toBeFalse()
            ->and($media->fresh()?->hasGeneratedConversion('thumb'))->toBeFalse();

        Event::assertNotDispatched(ConversionHasBeenCompleted::class);
    });
});
