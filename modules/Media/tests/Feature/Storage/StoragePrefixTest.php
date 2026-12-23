<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Models\Media;
use Modules\Media\Support\PathGenerator\DefaultPathGenerator;
use Modules\Media\Support\Prefix\DefaultMediaPrefix;
use Modules\Media\Support\Prefix\MediaPrefix;
use Modules\Media\Support\StorageOptions;

covers(DefaultMediaPrefix::class);
covers(StorageOptions::class);

describe('Media storage prefix', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        ensurePermissionExists(PermissionEnum::MediaCreate->value);
    });

    it('builds paths without a prefix by default', function (): void {
        $prefix = resolve(MediaPrefix::class);

        expect($prefix->basePath('avatars', 'photo.webp'))->toBe('avatars/photo.webp')
            ->and($prefix->directory('avatars'))->toBe('avatars')
            ->and($prefix->join('conversions/derived', 'abc', 'w32-hash.webp'))->toBe('conversions/derived/abc/w32-hash.webp');
    });

    it('rejects traversal segments in the configured prefix', function (): void {
        config(['media.storage.prefix' => 'tenant/../escape']);

        expect(fn (): string => resolve(MediaPrefix::class)->prefix())->toThrow(InvalidArgumentException::class);
    });

    it('rejects a joined segment that ends in a traversal part', function (): void {
        config(['media.storage.prefix' => '']);

        expect(fn (): string => resolve(MediaPrefix::class)->join('avatars/..', 'photo.webp'))
            ->toThrow(InvalidArgumentException::class);
    });

    it('merges visibility and the default cache control for storage options', function (): void {
        expect(StorageOptions::forVisibility('public'))->toBe([
            'visibility'   => 'public',
            'CacheControl' => 'max-age=604800',
        ]);
    });

    it('merges configured remote headers into storage options', function (): void {
        config(['media.remote.extra_headers' => ['CacheControl' => 'max-age=604800']]);

        expect(StorageOptions::forVisibility('private'))->toBe([
            'visibility'   => 'private',
            'CacheControl' => 'max-age=604800',
        ]);
    });

    it('stores and resolves uploads under the configured prefix', function (): void {
        config(['media.storage.prefix' => 'tenant-a']);
        config(['media.limits.allowed_extensions' => ['pdf']]);
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $response = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf'),
        ]);

        assertSuccessResponse($response, 201);

        $media = Media::query()->sole();

        expect($media->getPath())->toStartWith('tenant-a/default/');
        Storage::disk($media->disk)->assertExists($media->getPath() ?? '');
    });

    it('stores conversions under the prefix with the conversions disk', function (): void {
        config(['media.storage.prefix' => 'tenant-a']);
        config(['media.queue.conversions_by_default' => false]);
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $response = $this->post('/api/v1/media', [
            'file'            => UploadedFile::fake()->image('photo.jpg', 100, 100),
            'collection_name' => 'avatars',
        ]);

        assertSuccessResponse($response, 201);

        $media = Media::query()->firstOrFail();
        $conversionPath = $media->conversionPath('thumbnail');

        expect($conversionPath)->toBeString()
            ->and($conversionPath)->toStartWith('tenant-a/conversions/')
            ->and($media->conversions_disk)->toBe($media->disk);
        Storage::disk('public')->assertExists($conversionPath ?? '');
    });

    it('honours an adopter prefix implementation bound in the container', function (): void {
        $custom = new class implements MediaPrefix
        {
            public function prefix(): string
            {
                return 'tenant-x';
            }

            public function join(string ...$segments): string
            {
                return 'tenant-x/'.implode('/', $segments);
            }

            public function basePath(string $collectionName, string $fileName): string
            {
                return 'tenant-x/'.$collectionName.'/'.$fileName;
            }

            public function directory(string $collectionName): string
            {
                return 'tenant-x/'.$collectionName;
            }
        };

        app()->instance(MediaPrefix::class, $custom);

        $media = (new Media)->forceFill(['collection_name' => 'avatars', 'file_name' => 'photo.webp']);

        expect(resolve(MediaPrefix::class))->toBe($custom)
            ->and(resolve(DefaultPathGenerator::class)->getPath($media))->toBe('tenant-x/avatars/photo.webp');
    });

    it('uses the configured conversions disk for public media', function (): void {
        config(['media.storage.conversions_disk' => 'public']);
        config(['media.queue.conversions_by_default' => false]);
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $response = $this->post('/api/v1/media', [
            'file'            => UploadedFile::fake()->image('photo.jpg', 100, 100),
            'collection_name' => 'avatars',
        ]);

        assertSuccessResponse($response, 201);

        $media = Media::query()->sole();

        expect($media->disk)->toBe('public')
            ->and($media->conversions_disk)->toBe('public');
    });
});
