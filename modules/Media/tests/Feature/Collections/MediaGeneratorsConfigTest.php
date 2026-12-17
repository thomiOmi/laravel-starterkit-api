<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Database\Factories\MediaFactory;
use Modules\Media\Models\Media;
use Modules\Media\Support\Downloaders\MediaDownloader;
use Modules\Media\Support\FileNamer\MediaFileNamer;
use Modules\Media\Support\FileRemover\MediaFileRemover;
use Modules\Media\Support\PathGenerator\DefaultPathGenerator;
use Modules\Media\Support\Scanners\MediaScanner;
use Modules\Media\Support\UrlGenerator\DefaultUrlGenerator;
use Modules\Media\Support\UrlGenerator\MediaUrlGenerator;
use Modules\Media\Tests\Feature\Support\CustomPrefixPathGenerator as SupportCustomPrefixPathGenerator;
use Modules\Media\Tests\Feature\Support\FixedUrlGeneratorFake;
use Modules\Media\Tests\Feature\Support\FlatCustomPathGenerator;

covers(DefaultPathGenerator::class);
covers(DefaultUrlGenerator::class);

describe('Media generators config', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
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
            Relation::morphMap([], false);
        }
    });

    it('throws for invalid path generator config classes instead of falling back', function (): void {
        config(['media.storage.path_generator' => stdClass::class]);

        $media = MediaFactory::new()->createOne();

        expect(fn (): mixed => $media->getPath())
            ->toThrow(InvalidArgumentException::class, 'Invalid media strategy class');
    });

    it('throws for invalid strategy classes in config', function (string $configKey, string $contract): void {
        config([$configKey => stdClass::class, 'media.scanner.enabled' => true]);
        $this->app->forgetInstance($contract);

        expect(fn (): mixed => resolve($contract))
            ->toThrow(InvalidArgumentException::class, 'Invalid media strategy class');
    })->with([
        'url generator' => ['media.urls.generator', MediaUrlGenerator::class],
        'file namer' => ['media.storage.file_namer', MediaFileNamer::class],
        'downloader' => ['media.downloader.driver', MediaDownloader::class],
        'file remover' => ['media.storage.file_remover', MediaFileRemover::class],
        'scanner' => ['media.scanner.driver', MediaScanner::class],
    ]);

    it('throws for invalid per-model path generator config classes', function (): void {
        $owner = loginAsUser();
        config(['media.storage.custom_path_generators' => [
            $owner->getMorphClass() => stdClass::class,
        ]]);

        $media = MediaFactory::new()->forModel($owner)->createOne();

        expect(fn (): mixed => $media->getPath())
            ->toThrow(InvalidArgumentException::class, 'Invalid media path generator class');
    });

    it('throws for an invalid configured conversion job class', function (): void {
        config(['media.queue.conversions_by_default' => false, 'media.jobs.generate_conversion' => stdClass::class]);

        $owner = loginAsUser();
        $file = UploadedFile::fake()->image('photo.jpg', 100, 100);

        expect(fn (): mixed => $owner->addMedia($file)->onQueue()->toMediaCollection('avatars'))
            ->toThrow(InvalidArgumentException::class, 'Invalid media job class');
    });

    it('throws for an invalid configured image generator class', function (): void {
        config(['media.queue.conversions_by_default' => false, 'media.image_generators' => [stdClass::class]]);

        $owner = loginAsUser();
        $file = UploadedFile::fake()->image('photo.jpg', 100, 100);

        expect(fn (): mixed => $owner->addMedia($file)->toMediaCollection('avatars'))
            ->toThrow(InvalidArgumentException::class, 'Invalid media image generator class');
    });

    it('throws for an invalid configured width calculator class', function (): void {
        config(['media.queue.conversions_by_default' => false, 'media.responsive.generator' => stdClass::class]);

        $owner = loginAsUser();
        $file = UploadedFile::fake()->image('photo.jpg', 200, 100);

        expect(fn (): mixed => $owner->addMedia($file)->withResponsiveImages()->toMediaCollection('avatars'))
            ->toThrow(InvalidArgumentException::class, 'Invalid media width calculator class');
    });

    it('throws for an invalid configured placeholder generator class', function (): void {
        config([
            'media.queue.conversions_by_default' => false,
            'media.placeholder.enabled' => true,
            'media.placeholder.generator' => stdClass::class,
        ]);

        $owner = loginAsUser();
        $file = UploadedFile::fake()->image('photo.jpg', 2000, 1000);

        expect(fn (): mixed => $owner->addMedia($file)->withResponsiveImages()->toMediaCollection('avatars'))
            ->toThrow(InvalidArgumentException::class, 'Invalid media placeholder generator class');
    });

    it('fails when the no-op scanner is enabled in production', function (): void {
        config(['media.scanner.enabled' => true]);
        $this->app->instance('env', 'production');
        $this->app->forgetInstance(MediaScanner::class);

        expect(fn (): MediaScanner => resolve(MediaScanner::class))
            ->toThrow(RuntimeException::class, 'Media malware scanning is disabled');
    });

    it('warns when scanning is disabled in production', function (): void {
        config(['media.scanner.enabled' => false]);
        Event::fake([MessageLogged::class]);
        $this->app->instance('env', 'production');
        $this->app->forgetInstance(MediaScanner::class);

        resolve(MediaScanner::class);

        Event::assertDispatched(fn (MessageLogged $event): bool => $event->level === 'warning'
            && str_contains((string) $event->message, 'Media malware scanning is disabled'));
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

    it('stores eager conversions inside the custom conversions directory', function (): void {
        config(['media.queue.conversions_by_default' => false]);

        ensurePermissionExists(PermissionEnum::MediaCreate->value);

        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);
        config(['media.storage.custom_path_generators' => [
            $user->getMorphClass() => SupportCustomPrefixPathGenerator::class,
        ]]);

        $file = UploadedFile::fake()->image('photo.jpg', 100, 100);

        $response = $this->post('/api/v1/media', [
            'file' => $file,
            'collection_name' => 'avatars',
        ]);

        assertSuccessResponse($response, 201);

        $media = Media::query()->firstOrFail();

        expect($media->getPath())->toStartWith('custom-prefix/avatars/')
            ->and(Storage::disk($media->disk)->exists($media->getPath() ?? ''))->toBeTrue();

        $conversionPath = $media->conversionPath('thumbnail');

        expect($conversionPath)->toBeString()
            ->and($conversionPath)->toStartWith('custom-prefix/avatars/conversions/'.$media->id.'/')
            ->and(Storage::disk('public')->exists($conversionPath ?? ''))->toBeTrue();
    });

    it('removes replaced custom originals on single-file replacement', function (): void {
        $user = loginAsUser();
        config(['media.storage.custom_path_generators' => [
            $user->getMorphClass() => SupportCustomPrefixPathGenerator::class,
        ]]);

        $first = $user->addMedia(UploadedFile::fake()->image('first.jpg', 100, 100))->toMediaCollection('avatars');
        $oldOriginal = $first->getPath();
        $oldConversionPath = $first->conversionPath('thumbnail');
        $oldConversionDisk = $first->conversions_disk ?? $first->disk;

        $second = $user->addMedia(UploadedFile::fake()->image('second.jpg', 100, 100))->toMediaCollection('avatars');

        expect(Media::query()->where('model_id', $user->getKey())->where('collection_name', 'avatars')->count())->toBe(1)
            ->and($second->getPath())->toStartWith('custom-prefix/avatars/');

        Storage::disk($oldConversionDisk)->assertMissing(is_string($oldConversionPath) ? $oldConversionPath : '');
        Storage::disk($second->disk)->assertMissing(is_string($oldOriginal) ? $oldOriginal : '');
    });

    it('stores non-image uploads inside the custom originals directory', function (): void {
        ensurePermissionExists(PermissionEnum::MediaCreate->value);

        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);
        config(['media.storage.custom_path_generators' => [
            $user->getMorphClass() => SupportCustomPrefixPathGenerator::class,
        ]]);

        $file = UploadedFile::fake()->createWithContent('notes.txt', 'hello world');

        $response = $this->post('/api/v1/media', [
            'file' => $file,
            'collection_name' => 'documents',
        ]);

        assertSuccessResponse($response, 201);

        $media = Media::query()->firstOrFail();

        expect($media->getPath())->toStartWith('custom-prefix/documents/')
            ->and(Storage::disk($media->disk)->exists($media->getPath() ?? ''))->toBeTrue();
    });
    it('stores on-demand derived conversions inside the custom derived directory', function (): void {
        $owner = loginAsUser();
        config(['media.storage.custom_path_generators' => [
            $owner->getMorphClass() => SupportCustomPrefixPathGenerator::class,
        ]]);

        $media = MediaFactory::new()->forModel($owner)->createOne(['mime_type' => 'image/jpeg']);
        $file = UploadedFile::fake()->image('seed.jpg', 200, 100);
        Storage::disk('public')->put($media->getPath() ?? '', (string) $file->getContent());

        $this->getJson("/api/v1/media/{$media->id}/s/w_32")->assertOk();
        $this->getJson("/api/v1/media/{$media->id}/s/w_32")->assertOk();

        expect(Storage::disk('public')->allFiles('custom-prefix/default/conversions/derived/'.$media->id))->toHaveCount(1);
    });

    it('uses a custom url generator from config', function (): void {
        config(['media.urls.generator' => FixedUrlGeneratorFake::class]);

        $media = MediaFactory::new()->public()->createOne();
        $expiration = now()->addMinutes(15);

        expect($media->getUrl())->toBe('https://cdn.example.test/'.$media->file_name)
            ->and($media->getTemporaryUrl($expiration))->toBe('https://cdn.example.test/'.$media->file_name.'?expires='.$expiration->timestamp)
            ->and(resolve(MediaUrlGenerator::class)->getUrl($media))->toBe('https://cdn.example.test/'.$media->file_name);
    });

    it('resolves the full url against the application url', function (): void {
        config(['filesystems.disks.relative' => [
            'driver' => 'local',
            'root' => storage_path('app/relative'),
            'url' => '/relative',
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
});
