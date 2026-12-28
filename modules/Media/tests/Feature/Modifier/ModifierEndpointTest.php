<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Image;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Database\Factories\MediaFactory;
use Modules\Media\Http\Controllers\V1\MediaModifierController;
use Modules\Media\Models\Media;
use Modules\Media\Support\Conversions\Conversion;
use Modules\Media\Support\Conversions\ConversionModifierParser;

covers(MediaModifierController::class);

describe('GET /api/v1/media/{media}/s/{modifiers}', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        ensurePermissionExists(PermissionEnum::MediaView->value);
    });

    /**
     * Persist a media row plus real decodable bytes on the fake public disk.
     */
    function seedImageMedia(Model $owner, int $width = 200, int $height = 100, bool $public = false): Media
    {
        $factory = MediaFactory::new()->forModel($owner);

        if ($public) {
            $factory = $factory->public();
        }

        /** @var Media $media */
        $media = $factory->createOne(['mime_type' => 'image/jpeg']);

        $file = UploadedFile::fake()->image('seed.jpg', $width, $height);
        Storage::disk('public')->put($media->getPath() ?? '', (string) $file->getContent());

        return $media;
    }

    it('rate limits modifier requests with the media-modifier limiter', function (): void {
        config(['rate-limiting.media_modifier.limit' => 1]);
        $user = loginAsUser();
        $media = seedImageMedia($user);

        $first = $this->getJson("/api/v1/media/{$media->id}/s/w_32");
        $second = $this->getJson("/api/v1/media/{$media->id}/s/w_48");

        $first->assertOk();
        assertProblemResponse($second, 429, 'rate-limit-exceeded');
    });

    it('does not persist an on-demand modifier as a generated conversion', function (): void {
        $user = loginAsUser();
        $media = seedImageMedia($user);

        $this->getJson("/api/v1/media/{$media->id}/s/w_32")->assertOk();

        expect($media->fresh()?->generated_conversions)->not->toHaveKey('modifier');
    });

    it('returns 503 when the derived conversion lock is busy', function (): void {
        $user = loginAsUser();
        $media = seedImageMedia($user);

        $version = $media->sha256 ?? (string) ($media->updated_at?->format('U.u') ?? '0');
        $cacheKey = Conversion::toCacheKey(ConversionModifierParser::parse('w_32'), $version);
        $lock = Cache::lock('media:derived:'.$media->id.':'.$cacheKey, 60);

        expect($lock->get())->toBeTrue();

        try {
            $response = $this->getJson("/api/v1/media/{$media->id}/s/w_32");

            assertProblemResponse($response, 503);
        } finally {
            $lock->release();
        }
    });

    it('serves a resized webp conversion with long-lived cache headers', function (): void {
        $user = loginAsUser();
        $media = seedImageMedia($user);

        $response = $this->getJson("/api/v1/media/{$media->id}/s/w_32");

        $response->assertOk();
        expect($response->headers->get('Content-Type'))->toContain('image/webp')
            ->and($response->headers->get('Cache-Control'))->toContain('private')
            ->and($response->headers->get('Cache-Control'))->toContain('no-store')
            ->and($response->headers->get('ETag'))->toBeString();

        $image = imagecreatefromstring((string) $response->streamedContent());
        throw_unless($image instanceof GdImage, RuntimeException::class, 'The conversion response is not a decodable image.');

        expect(imagesx($image))->toBe(32)
            ->and(imagesy($image))->toBeLessThanOrEqual(100);
    });

    it('serves a freshly generated conversion of public media with a long public cache lifetime', function (): void {
        $user = loginAsUser();
        $media = seedImageMedia($user, public: true);

        $response = $this->getJson("/api/v1/media/{$media->id}/s/w_32");

        $response->assertOk();

        $cacheControl = (string) $response->headers->get('Cache-Control');

        expect($cacheControl)->toContain('public')
            ->and($cacheControl)->toContain('max-age=31536000')
            ->and($cacheControl)->not->toContain('private')
            ->and($cacheControl)->not->toContain('no-store');
    });

    it('streams a freshly generated conversion from disk without decoding it again', function (): void {
        $user = loginAsUser();
        $media = seedImageMedia($user, public: true);

        Image::shouldReceive('fromStorage')->never();

        $this->getJson("/api/v1/media/{$media->id}/s/w_32")->assertOk();
    });

    it('serves a disk cached conversion of public media with a long public cache lifetime', function (): void {
        $user = loginAsUser();
        $media = seedImageMedia($user, public: true);
        $url = "/api/v1/media/{$media->id}/s/w_32";

        $this->getJson($url)->assertOk();

        $cached = $this->getJson($url);

        $cached->assertOk();

        $cacheControl = (string) $cached->headers->get('Cache-Control');

        expect($cacheControl)->toContain('public')
            ->and($cacheControl)->toContain('max-age=31536000')
            ->and($cacheControl)->not->toContain('private')
            ->and($cacheControl)->not->toContain('no-store');
    });

    it('serves private media with a private non cacheable lifetime when disk cached', function (): void {
        $user = loginAsUser();
        $media = seedImageMedia($user);
        $url = "/api/v1/media/{$media->id}/s/w_32";

        $this->getJson($url)->assertOk();

        $cached = $this->getJson($url);

        $cached->assertOk();

        $cacheControl = (string) $cached->headers->get('Cache-Control');

        expect($cacheControl)->toContain('private')
            ->and($cacheControl)->toContain('no-store')
            ->and($cacheControl)->not->toContain('public');
    });

    it('stores on-demand conversions on the configured conversion disk', function (): void {
        Storage::fake('attachments');
        $user = loginAsUser();
        $media = seedImageMedia($user);
        $media->forceFill(['conversions_disk' => 'attachments'])->save();

        $response = $this->getJson("/api/v1/media/{$media->id}/s/w_32");

        $response->assertOk();
        expect(Storage::disk('attachments')->allFiles('conversions/derived/'.$media->id))->toHaveCount(1)
            ->and(Storage::disk('public')->allFiles('conversions/derived/'.$media->id))->toBeEmpty();
    });

    it('honours the requested jpg format', function (): void {
        $user = loginAsUser();
        $media = seedImageMedia($user);

        $response = $this->getJson("/api/v1/media/{$media->id}/s/w_64,f_jpg");

        $response->assertOk();

        expect($response->headers->get('Content-Type'))->toContain('image/jpeg');
    });

    it('parses s/320x200 shorthand', function (): void {
        $user = loginAsUser();
        $media = seedImageMedia($user, width: 100, height: 100);

        $response = $this->getJson("/api/v1/media/{$media->id}/s/w_320,h_200");

        $response->assertOk();

        $image = imagecreatefromstring((string) $response->streamedContent());
        throw_unless($image instanceof GdImage, RuntimeException::class, 'The conversion response is not a decodable image.');

        // Should be scaled to fit within 320x200, not upscaled beyond 100x100
        expect(imagesx($image))->toBeLessThanOrEqual(100);
    });

    it('fits s/320x200 inside the box without cropping or upscaling', function (): void {
        $user = loginAsUser();
        // Wider than the box on purpose. An ignored modifier would stay
        // 400x100, and a crop-to-fill implementation would return exactly
        // 320x200. Only fit-within-box keeps the 4:1 ratio and lands on
        // 320x80, which is what Image::scale() (Intervention scaleDown) does.
        $media = seedImageMedia($user, width: 400, height: 100);

        $response = $this->getJson("/api/v1/media/{$media->id}/s/w_320,h_200");

        $response->assertOk();

        $image = imagecreatefromstring((string) $response->streamedContent());
        throw_unless($image instanceof GdImage, RuntimeException::class, 'The conversion response is not a decodable image.');

        expect(imagesx($image))->toBe(320)
            ->and(imagesy($image))->toBe(80);
    });

    it('returns 304 when the etag still matches', function (): void {
        $user = loginAsUser();
        $media = seedImageMedia($user);

        $first = $this->getJson("/api/v1/media/{$media->id}/s/w_48");
        $etag = (string) $first->headers->get('ETag');

        $second = $this->getJson("/api/v1/media/{$media->id}/s/w_48", ['If-None-Match' => $etag]);

        $second->assertNotModified();
        expect($second->headers->get('ETag'))->toBe($etag)
            ->and((string) $second->getContent())->toBeEmpty();
    });

    it('changes the derived cache identity when the media content version changes', function (): void {
        $user = loginAsUser();
        $media = seedImageMedia($user);
        $media->forceFill(['sha256' => str_repeat('a', 64)])->save();

        $first = $this->getJson("/api/v1/media/{$media->id}/s/w_48");
        $first->assertOk();

        $firstFiles = Storage::disk('public')->allFiles('conversions/derived/'.$media->id);
        expect($firstFiles)->toHaveCount(1);

        $media->forceFill(['sha256' => str_repeat('b', 64)])->save();

        $second = $this->getJson("/api/v1/media/{$media->id}/s/w_48");

        $second->assertOk();

        $secondFiles = Storage::disk('public')->allFiles('conversions/derived/'.$media->id);
        expect($second->headers->get('ETag'))->not->toBe($first->headers->get('ETag'))
            ->and($secondFiles)->toHaveCount(2);
    });

    it('never upscales beyond the original dimensions', function (): void {
        $user = loginAsUser();
        $media = seedImageMedia($user, width: 50, height: 40);

        $response = $this->getJson("/api/v1/media/{$media->id}/s/w_2000");

        $response->assertOk();

        $image = imagecreatefromstring((string) $response->streamedContent());
        throw_unless($image instanceof GdImage, RuntimeException::class, 'The conversion response is not a decodable image.');

        expect(imagesx($image))->toBe(50)
            ->and(imagesy($image))->toBe(40);
    });

    it('keeps the derived cache bounded per media', function (): void {
        config(['media.derived.max_files_per_media' => 2]);
        $user = loginAsUser();
        $media = seedImageMedia($user);
        $directory = 'conversions/derived/'.$media->id;
        $paths = [];

        foreach (['w_32', 'w_48', 'w_64'] as $index => $modifiers) {
            $this->getJson("/api/v1/media/{$media->id}/s/{$modifiers}")->assertOk();

            $new = array_values(array_diff(Storage::disk('public')->files($directory), $paths));
            throw_unless(count($new) === 1, RuntimeException::class, 'Expected one new derived file.');
            $paths[] = $new[0];
            // Distinct ages so the eviction order is deterministic.
            touch(Storage::disk('public')->path($new[0]), now()->subMinutes(10 - $index)->getTimestamp());
        }

        expect(Storage::disk('public')->exists($paths[0]))->toBeFalse()
            ->and(Storage::disk('public')->exists($paths[1]))->toBeTrue()
            ->and(Storage::disk('public')->exists($paths[2]))->toBeTrue();
    });

    it('caches the generated derived conversion on disk and serves later requests from it', function (): void {
        $user = loginAsUser();
        $media = seedImageMedia($user);

        $first = $this->getJson("/api/v1/media/{$media->id}/s/w_32");
        $first->assertOk();

        expect(Storage::disk('public')->allFiles('conversions/derived/'.$media->id))->toHaveCount(1);

        // Remove the original to prove the next response comes from the cache.
        Storage::disk('public')->delete($media->getPath() ?? '');

        $second = $this->getJson("/api/v1/media/{$media->id}/s/w_32");
        $second->assertOk();
        expect($second->headers->get('ETag'))->toBe($first->headers->get('ETag'))
            ->and(Storage::disk('public')->exists($media->getPath() ?? ''))->toBeFalse()
            ->and(Storage::disk('public')->allFiles('conversions/derived/'.$media->id))->toHaveCount(1);
    });

    it('rejects out-of-bounds widths and unsupported formats', function (string $modifiers): void {
        $user = loginAsUser();
        $media = seedImageMedia($user);

        $response = $this->getJson("/api/v1/media/{$media->id}/s/{$modifiers}");

        assertProblemResponse($response, 422, 'validation');
    })->with([
        'width below minimum'   => '0',
        'width above maximum'   => '2001',
        'unsupported format'    => '64/f/tiff',
        'unknown fit'           => '64/fit/stretch',
        'extract above maximum' => 'extract_0_0_5000_100',
        'gamma above maximum'   => 'gamma_99',
    ]);

    it('honours the fit modifier on derived conversions', function (): void {
        $user = loginAsUser();
        $media = seedImageMedia($user, width: 200, height: 100);

        $response = $this->getJson("/api/v1/media/{$media->id}/s/w_64,h_64,fit_cover");

        $response->assertOk();

        $image = imagecreatefromstring((string) $response->streamedContent());
        throw_unless($image instanceof GdImage, RuntimeException::class, 'The conversion response is not a decodable image.');

        expect(imagesx($image))->toBe(64)
            ->and(imagesy($image))->toBe(64)
            ->and(Storage::disk('public')->allFiles('conversions/derived/'.$media->id))->toHaveCount(1);
    });

    it('rejects non-image media with a problem response', function (): void {
        $user = loginAsUser();
        $media = MediaFactory::new()->forModel($user)->createOne(['mime_type' => 'application/pdf']);
        Storage::disk('public')->put($media->getPath() ?? '', "%PDF-1.4\n");

        $response = $this->getJson("/api/v1/media/{$media->id}/s/w_64");

        assertProblemResponse($response, 422, 'validation');
    });

    it('forbids viewers without ownership or the view permission', function (): void {
        $owner = loginAsUser();
        seedImageMedia($owner);
        loginAsUser();

        $media = Media::query()->where('model_id', $owner->id)->sole();
        $response = $this->getJson("/api/v1/media/{$media->id}/s/w_64");

        assertProblemResponse($response, 403);
    });

    it('allows staff with the view permission to read foreign media', function (): void {
        $owner = loginAsUser();
        $media = seedImageMedia($owner);
        $staff = loginAsUser();
        $staff->givePermissionTo(PermissionEnum::MediaView->value);

        $response = $this->getJson("/api/v1/media/{$media->id}/s/w_40");

        $response->assertOk();
    });

    it('rejects unauthenticated requests', function (): void {
        $this->getJson('/api/v1/media/01AAAAAAAAAAAAAAAAAAAAAAAA/s/w_64')->assertUnauthorized();
    });

    it('returns 404 for unknown media', function (): void {
        loginAsUser();

        $this->getJson('/api/v1/media/01AAAAAAAAAAAAAAAAAAAAAAAA/s/w_64')->assertNotFound();
    });

    it('returns a problem response when the underlying file is missing', function (): void {
        $user = loginAsUser();
        $media = MediaFactory::new()->forModel($user)->createOne(['mime_type' => 'image/jpeg']);

        $response = $this->getJson("/api/v1/media/{$media->id}/s/w_64");

        assertProblemResponse($response, 404, 'resource-not-found');
    });

    /**
     * Persist a media row with arbitrary bytes on the fake disk.
     */
    function seedRawMedia(Model $owner, string $mime, string $bytes, string $name): Media
    {
        /** @var Media $media */
        $media = MediaFactory::new()->forModel($owner)->createOne([
            'mime_type' => $mime,
            'file_name' => $name,
        ]);
        Storage::disk($media->disk)->put($media->getPath() ?? '', $bytes);

        return $media;
    }

    function animatedGifBytes(): string
    {
        $base64 = 'R0lGODlhIAAgAPcfMQAAACQAAEgAAGwAAJAAALQAANgAAPwAAAAkACQkAEgkAGwkAJAkALQkANgkAPwkAABIACRIAEhIAGxIAJBIALRIANhIAPxIAABsACRsAEhsAGxsAJBsALRsANhsAPxsAACQACSQAEiQAGyQAJCQALSQANiQAPyQAAC0ACS0AEi0AGy0AJC0ALS0ANi0APy0AADYACTYAEjYAGzYAJDYALTYANjYAPzYAAD8ACT8AEj8AGz8AJD8ALT8ANj8APz8AAAAVSQAVUgAVWwAVZAAVbQAVdgAVfwAVQAkVSQkVUgkVWwkVZAkVbQkVdgkVfwkVQBIVSRIVUhIVWxIVZBIVbRIVdhIVfxIVQBsVSRsVUhsVWxsVZBsVbRsVdhsVfxsVQCQVSSQVUiQVWyQVZCQVbSQVdiQVfyQVQC0VSS0VUi0VWy0VZC0VbS0Vdi0Vfy0VQDYVSTYVUjYVWzYVZDYVbTYVdjYVfzYVQD8VST8VUj8VWz8VZD8VbT8Vdj8Vfz8VQAAqiQAqkgAqmwAqpAAqrQAqtgAqvwAqgAkqiQkqkgkqmwkqpAkqrQkqtgkqvwkqgBIqiRIqkhIqmxIqpBIqrRIqthIqvxIqgBsqiRsqkhsqmxsqpBsqrRsqthsqvxsqgCQqiSQqkiQqmyQqpCQqrSQqtiQqvyQqgC0qiS0qki0qmy0qpC0qrS0qti0qvy0qgDYqiTYqkjYqmzYqpDYqrTYqtjYqvzYqgD8qiT8qkj8qmz8qpD8qrT8qtj8qvz8qgAA/yQA/0gA/2wA/5AA/7QA/9gA//wA/wAk/yQk/0gk/2wk/5Ak/7Qk/9gk//wk/wBI/yRI/0hI/2xI/5BI/7RI/9hI//xI/wBs/yRs/0hs/2xs/5Bs/7Rs/9hs//xs/wCQ/ySQ/0iQ/2yQ/5CQ/7SQ/9iQ//yQ/wC0/yS0/0i0/2y0/5C0/7S0/9i0//y0/wDY/yTY/0jY/2zY/5DY/7TY/9jY//zY/wD8/yT8/0j8/2z8/5D8/7T8/9j8//z8/yH/C05FVFNDQVBFMi4wAwEAAAAh+QQEBAAfACwAAAAAIAAgAAAIWQAPCBxIsKDBgwgTKlzIsGFBAwchGpT40KHFixgzakRIkWDHgR8FhtxIsqTJiCgnpjzJsqVLkCs9xnxJsybHmSJx2tzJs6LKnz57Cn05sqjOoUhdGgUqU2BAACH5BAUEAAAALB8AHwABAAEAAAgEAAEEBAAh+QQFBAAAACwfAB8AAQABAAAIBAABBAQAIfkEBQQAAAAsAAAAACAAIAAACFgAAQEbSBCYwIIDDyJUiLChw4cQI0qcSLEiRIYEMSZ0qNGix48gQz7sSJKjyJMoU54s2ZClypcwUbosODOmzZsha25sibOnT55AF5r8SbQozaFCgxpdmjIgACH5BAUEAAAALB8AHwABAAEAAAgEAAEEBAAh+QQFBAAAACwfAB8AAQABAAAIBAABBAQAOw==';

        return base64_decode($base64, true);
    }

    function animatedPngBytes(): string
    {
        $png = (string) UploadedFile::fake()->image('anim.png', 32, 32)->getContent();
        $unpacked = unpack('N', substr($png, 8, 4));
        $length = is_array($unpacked) ? ($unpacked[1] ?? null) : null;
        throw_unless(is_int($length), RuntimeException::class, 'IHDR length missing.');

        $data = pack('NNN', 2, 0, 0);
        $chunk = pack('N', strlen($data)).'acTL'.$data.pack('N', crc32('acTL'.$data));

        return substr($png, 0, 20 + $length).$chunk.substr($png, 20 + $length);
    }

    function brokenAnimatedWebpBytes(): string
    {
        $base64 = 'UklGRuQAAABXRUJQVlA4WAoAAAASAAAAHwAAHwAAQU5JTQYAAAD/////AABBTk1GWAAAAAAAAAAAAB8AAB8AACgAAABWUDggQAAAAFADAJ0BKiAAIAA+kUKcSiWjoqGoCACwEgllAMaqgABAURwAAP7u09/+47A3Xi3/+5wP+5wP+5wP42ykJ2cKAABBTk1GWAAAAAAAAAAAAB8AAB8AACgAAABWUDggQAAAAFADAJ0BKiAAIAA+kUKcSiWjoqGoCACwEgllAMaqgABAURwAAP7u09/+47A3Xi3/+5wP+5wP+5wP42ykJ2cKAAA=';
        $bytes = base64_decode($base64, true);

        return substr($bytes, 0, 120);
    }

    it('returns 422 for images that cannot be decoded', function (string $mime, string $kind, string $bytes): void {
        $user = loginAsUser();
        $media = seedRawMedia($user, $mime, $bytes, $kind.'.bin');
        $url = "/api/v1/media/{$media->id}/s/w_32";

        $response = $this->getJson($url);

        assertProblemResponse($response, 422);
        expect($response->json('errors.media.0'))->toBe(__('validation.media_not_transformable'))
            ->and(Storage::disk($media->conversions_disk ?? $media->disk)->files($media->getDerivedConversionsDirectory()))->toBeEmpty();

        // The derived lock must be released after the failed attempt.
        $startedAt = microtime(true);
        $this->getJson($url)->assertUnprocessable();
        expect(microtime(true) - $startedAt)->toBeLessThan(5.0);
    })->with([
        'heic'          => ['image/heic', 'heic', 'raw heic bytes'],
        'heif'          => ['image/heif', 'heif', 'raw heif bytes'],
        'animated webp' => ['image/webp', 'webp', brokenAnimatedWebpBytes()],
        'truncated png' => ['image/png', 'png', substr((string) UploadedFile::fake()->image('broken.png', 32, 32)->getContent(), 0, 40)],
    ]);

    it('keeps animated gif and apng modifiers working', function (string $mime, string $bytes): void {
        $user = loginAsUser();
        $media = seedRawMedia($user, $mime, $bytes, 'animated.bin');

        $response = $this->getJson("/api/v1/media/{$media->id}/s/w_32");

        $response->assertOk();

        expect($response->headers->get('Content-Type'))->toContain('image/webp');
    })->with([
        'animated gif' => ['image/gif', animatedGifBytes()],
        'animated png' => ['image/png', animatedPngBytes()],
    ]);
});
