<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use League\Flysystem\FilesystemAdapter;
use Modules\Media\Concerns\InteractsWithMedia;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Contracts\MediaAdder;
use Modules\Media\Database\Factories\MediaFactory;
use Modules\Media\Models\Media;
use Modules\Media\Support\Conversions\Conversion;
use Modules\Media\Support\MediaManager;
use Modules\Media\Tests\Feature\Support\CustomPrefixPathGenerator as SupportCustomPrefixPathGenerator;
use Modules\Media\Tests\Feature\Support\FixedUrlGeneratorFake;
use Modules\Media\Tests\Feature\Support\FlatCustomPathGenerator;

covers(Media::class);

describe('Media model', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        config(['media.queue.conversions_by_default' => false]);
    });

    function mediaModelOwner(): Model&HasMedia
    {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaCollections(): void
            {
                $this->addMediaCollection('avatars')->visibility('public');
                $this->addMediaCollection('gallery');
            }
        });

        $owner->setAttribute('id', (string) Str::ulid());
        $owner->setAttribute('name', 'Copy Owner');
        $owner->setAttribute('email', 'copy-'.uniqid().'@example.com');
        $owner->setAttribute('password', bcrypt('password'));
        $owner->exists = true;

        DB::table('users')->insert([
            'id'         => $owner->getKey(),
            'name'       => 'Copy Owner',
            'email'      => $owner->getAttribute('email'),
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $owner;
    }

    function convertingMediaOwner(): Model&HasMedia
    {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaCollections(): void
            {
                $this->addMediaCollection('avatars')->visibility('public')->withResponsiveImages();
            }

            public function registerMediaConversions(?Media $media = null): void
            {
                $this->addMediaConversion('thumb')->width(32)->height(32)->nonQueued();
            }
        });

        $owner->setAttribute('id', (string) Str::ulid());
        $owner->setAttribute('name', 'Converting Owner');
        $owner->setAttribute('email', 'converting-'.uniqid().'@example.com');
        $owner->setAttribute('password', bcrypt('password'));
        $owner->exists = true;

        DB::table('users')->insert([
            'id'         => $owner->getKey(),
            'name'       => 'Converting Owner',
            'email'      => $owner->getAttribute('email'),
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $owner;
    }

    it('copies generated conversions and responsive entries only when asked', function (): void {
        config(['media.responsive.widths' => [32]]);
        $source = convertingMediaOwner();
        $target = mediaModelOwner();

        $media = $source->addMedia(UploadedFile::fake()->image('photo.jpg', 100, 80))->toMediaCollection('avatars');

        expect($media->hasGeneratedConversion('thumb'))->toBeTrue()
            ->and($media->responsive_images)->not->toBe([]);

        $plain = $media->copy($target, 'gallery');
        expect($plain->hasGeneratedConversion('thumb'))->toBeFalse();

        $copied = $media->copyWithConversions($target, 'gallery');
        $disk = Storage::disk($copied->conversions_disk ?? $copied->disk);

        expect($copied->hasGeneratedConversion('thumb'))->toBeTrue()
            ->and($copied->responsive_images)->not->toBe([]);

        $disk->assertExists($copied->conversionPath('thumb') ?? '');

        $responsive = is_array($copied->responsive_images) ? $copied->responsive_images : [];

        foreach ($responsive as $entries) {
            foreach ($entries as $entry) {
                $disk->assertExists($entry['path']);
            }
        }
    });

    it('uses a custom path generator from config', function (): void {
        config(['media.storage.path_generator' => FlatCustomPathGenerator::class]);

        $media = MediaFactory::new()->public()->createOne();

        expect($media->getPath())->toBe('custom/'.$media->file_name);
    });

    it('uses a custom path generator only for the configured model', function (): void {
        $owner = loginAsUser();
        config(['media.storage.custom_path_generators' => [
            $owner->getMorphClass() => FlatCustomPathGenerator::class,
        ]]);

        $owned = MediaFactory::new()->forModel($owner)->createOne();
        $orphan = MediaFactory::new()->createOne();

        expect($owned->getPath())->toBe('custom/'.$owned->file_name)
            ->and($orphan->getPath())->toBe($orphan->collection_name.'/'.$orphan->file_name);
    });

    it('resolves custom path generators keyed by morph alias', function (): void {
        $owner = loginAsUser();
        $previousMap = Relation::morphMap();
        Relation::morphMap(['member' => $owner::class]);

        try {
            config(['media.storage.custom_path_generators' => [
                'member' => FlatCustomPathGenerator::class,
            ]]);

            $owned = MediaFactory::new()->forModel($owner)->createOne();
            $orphan = MediaFactory::new()->createOne();

            expect($owned->model_type)->toBe('member')
                ->and($owned->getPath())->toBe('custom/'.$owned->file_name)
                ->and($orphan->getPath())->toBe($orphan->collection_name.'/'.$orphan->file_name);
        } finally {
            Relation::morphMap($previousMap, false);
        }
    });

    it('throws for invalid path generator config classes instead of falling back', function (): void {
        config(['media.storage.path_generator' => stdClass::class]);

        $media = MediaFactory::new()->createOne();

        expect(fn (): mixed => $media->getPath())
            ->toThrow(InvalidArgumentException::class, 'Invalid media strategy class');
    });

    it('throws for invalid per-model path generator config classes', function (): void {
        $owner = loginAsUser();
        config(['media.storage.custom_path_generators' => [
            $owner->getMorphClass() => stdClass::class,
        ]]);

        $media = MediaFactory::new()->forModel($owner)->createOne();

        expect(fn (): mixed => $media->getPath())
            ->toThrow(InvalidArgumentException::class, 'Invalid media path generator class');
    });

    it('resolves derivative directories through the per-model path generator', function (): void {
        $owner = loginAsUser();
        config(['media.storage.custom_path_generators' => [
            $owner->getMorphClass() => SupportCustomPrefixPathGenerator::class,
        ]]);

        $media = MediaFactory::new()->forModel($owner, 'avatars')->createOne(['file_name' => 'photo.webp']);

        expect($media->getConversionsDirectory())->toBe('custom-prefix/avatars/conversions/'.$media->id)
            ->and($media->getDerivedConversionsDirectory())->toBe('custom-prefix/avatars/conversions/derived/'.$media->id)
            ->and($media->getResponsiveImagesDirectory())->toBe('custom-prefix/avatars/responsive-images');
    });

    it('uses a custom url generator from config', function (): void {
        config(['media.urls.generator' => FixedUrlGeneratorFake::class]);

        $media = MediaFactory::new()->public()->createOne();
        $expiration = now()->addMinutes(15);

        expect($media->getUrl())->toBe('https://cdn.example.test/'.$media->file_name)
            ->and($media->getTemporaryUrl($expiration))->toBe('https://cdn.example.test/'.$media->file_name.'?expires='.$expiration->timestamp)
            ->and(resolve(MediaManager::class)->urlGenerator()->getUrl($media))->toBe('https://cdn.example.test/'.$media->file_name);
    });

    it('resolves the full url against the application url', function (): void {
        config(['filesystems.disks.relative' => [
            'driver' => 'local',
            'root'   => storage_path('app/relative'),
            'url'    => '/relative',
        ]]);

        $media = MediaFactory::new()->public()->createOne(['disk' => 'relative']);

        expect($media->getUrl())->toBe('/relative/'.$media->getPath())
            ->and($media->getFullUrl())->toBe(url('/relative/'.$media->getPath()));
    });

    it('appends a version query string when version_urls is enabled', function (): void {
        config(['media.urls.versioned' => true]);

        $media = MediaFactory::new()->public()->createOne();

        expect($media->getUrl() ?? '')->toMatch('/\?v=\d+$/');
    });

    it('omits the version query string by default', function (): void {
        $media = MediaFactory::new()->public()->createOne();

        expect($media->getUrl() ?? '')->not->toContain('?v=');
    });

    it('uses the configured default lifetime for signed urls', function (): void {
        config(['media.urls.temporary_lifetime' => 60]);

        $media = MediaFactory::new()->createOne();
        parse_str((string) parse_url($media->signedUrl(), PHP_URL_QUERY), $query);
        $expires = (int) ($query['expires'] ?? 0);

        expect($expires)->toBeGreaterThanOrEqual(now()->addMinutes(59)->timestamp)
            ->and($expires)->toBeLessThanOrEqual(now()->addMinutes(61)->timestamp);
    });

    it('signs the original file route when given only an expiration', function (): void {
        // A disk without serving support forces the fallback to a Laravel signed route.
        config(['filesystems.disks.unsigned' => [
            'driver' => 'local',
            'root'   => storage_path('app/private'),
            'serve'  => false,
        ]]);

        $media = MediaFactory::new()->createOne(['disk' => 'unsigned']);
        $expiration = now()->addMinutes(15);

        $url = $media->getTemporaryUrl($expiration);

        expect($url)->toContain('/api/v1/media/'.$media->id.'/file')
            ->and($url)->toContain('expires='.$expiration->timestamp)
            ->and($url)->toContain('signature=')
            ->and($url)->not->toContain('conversion');
    });

    it('accepts an optional conversion parameter after the expiration', function (): void {
        $method = new ReflectionMethod(Media::class, 'getTemporaryUrl');

        expect($method->getNumberOfParameters())->toBe(2)
            ->and($method->getParameters()[0]->getName())->toBe('expiration')
            ->and($method->getParameters()[1]->getName())->toBe('conversion')
            ->and($method->getParameters()[1]->isOptional())->toBeTrue();
    });

    it('returns the first available conversion and falls back to the original', function (): void {
        $user = loginAsUser();
        $media = MediaFactory::new()->forModel($user)->public()->createOne([
            'generated_conversions' => ['thumbnail' => true, 'medium' => false],
        ]);

        $stem = pathinfo(resolve(MediaManager::class)->fileNamer()->conversionFileName($media->file_name, new Conversion('thumbnail')), PATHINFO_FILENAME);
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

    it('reads oriented dimensions from metadata', function (): void {
        $media = MediaFactory::new()->createOne(['metadata' => ['width' => 640, 'height' => 480]]);
        $withoutMetadata = MediaFactory::new()->createOne(['metadata' => null]);

        expect($media->width())->toBe(640)
            ->and($media->height())->toBe(480)
            ->and($media->dimensions())->toBe(['width' => 640, 'height' => 480])
            ->and($withoutMetadata->width())->toBeNull()
            ->and($withoutMetadata->height())->toBeNull()
            ->and($withoutMetadata->dimensions())->toBeNull();
    });

    it('stores custom properties through the accessors', function (): void {
        $media = MediaFactory::new()->createOne(['custom_properties' => ['alt' => 'old', 'flag' => true]]);

        expect($media->getCustomProperty('alt'))->toBe('old')
            ->and($media->getCustomProperty('missing', 'fallback'))->toBe('fallback')
            ->and($media->hasCustomProperty('flag'))->toBeTrue()
            ->and($media->hasCustomProperty('missing'))->toBeFalse();

        $media->setCustomProperty('alt', 'new');
        $media->forgetCustomProperty('flag');

        expect($media->custom_properties)->toBe(['alt' => 'new']);
    });

    it('exposes the generated conversion flags as a collection', function (): void {
        $media = MediaFactory::new()->createOne(['generated_conversions' => ['thumb' => true, 'medium' => false]]);

        expect($media->getGeneratedConversions()->all())->toBe(['thumb' => true, 'medium' => false]);
    });

    it('reports responsive image presence per key', function (): void {
        $media = MediaFactory::new()->createOne([
            'responsive_images' => ['original' => [32 => ['path' => '32-photo.webp', 'size' => 10]]],
        ]);

        expect($media->hasResponsiveImages())->toBeTrue()
            ->and($media->hasResponsiveImages('thumb'))->toBeFalse();
    });

    it('lists conversion names from the owning model', function (): void {
        $owner = convertingMediaOwner();
        $media = MediaFactory::new()->forModel($owner)->createOne();

        expect($media->getMediaConversionNames())->toContain('thumb');
    });

    it('tracks generated conversion flags', function (): void {
        $media = MediaFactory::new()->createOne(['generated_conversions' => ['thumb' => true]]);

        expect($media->hasGeneratedConversion('thumb'))->toBeTrue()
            ->and($media->hasGeneratedConversion('missing'))->toBeFalse();

        $media->markAsConversionNotGenerated('thumb');
        $media->markAsConversionNotGenerated('new');

        expect($media->hasGeneratedConversion('thumb'))->toBeFalse()
            ->and($media->generated_conversions)->toMatchArray(['thumb' => false, 'new' => false]);
    });

    it('reports public visibility', function (): void {
        expect(MediaFactory::new()->public()->createOne()->isPublic())->toBeTrue()
            ->and(MediaFactory::new()->createOne()->isPublic())->toBeFalse();
    });

    it('copies and moves media between owners preserving the file content', function (): void {
        $sourceOwner = mediaModelOwner();
        $targetOwner = mediaModelOwner();
        $media = $sourceOwner->addMedia(UploadedFile::fake()->image('photo.jpg', 40, 40))->toMediaCollection('gallery');
        $content = Storage::disk($media->disk)->get($media->getPath() ?? '');

        $copied = $media->copy($targetOwner, 'avatars');

        expect($copied->collection_name)->toBe('avatars')
            ->and(Media::query()->whereKey($media->id)->exists())->toBeTrue()
            ->and(Storage::disk($copied->disk)->get($copied->getPath() ?? ''))->toBe($content);

        $moved = $media->move($targetOwner, 'gallery');

        expect(Media::query()->whereKey($media->id)->exists())->toBeFalse()
            ->and($moved->collection_name)->toBe('gallery');
    });

    it('applies the file adder callback when copying', function (): void {
        $sourceOwner = mediaModelOwner();
        $targetOwner = mediaModelOwner();
        $media = $sourceOwner->addMedia(UploadedFile::fake()->image('photo.jpg', 40, 40))->toMediaCollection('gallery');

        $copied = $media->copy($targetOwner, 'avatars', null, null, function (MediaAdder $adder): void {
            $adder->withCustomProperties(['via' => 'callback']);
        });

        expect($copied->custom_properties)->toMatchArray(['via' => 'callback']);
    });

    it('rejects copying to a model without the media contract', function (): void {
        $media = MediaFactory::new()->createOne();
        $target = new class extends Model {};

        expect(fn (): mixed => $media->copy($target))->toThrow(RuntimeException::class, 'Target model must implement HasMedia.');
    });
});
