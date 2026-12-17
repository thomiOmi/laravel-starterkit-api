<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Events\MediaHasBeenAdded;
use Modules\Media\Http\Controllers\V1\MediaUploadController;
use Modules\Media\Models\Media;
use Modules\Media\Tests\Feature\Support\ConstantFileNamer;
use Modules\Media\Tests\Feature\Support\SupportingImageGeneratorFake;

covers(MediaUploadController::class);

describe('POST /api/v1/media', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        ensurePermissionExists(PermissionEnum::MediaCreate->value);
        config(['media.queue.conversions_by_default' => false]);
    });

    it('stores the upload and returns the created media', function (): void {
        Event::fake([MediaHasBeenAdded::class]);
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $response = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->image('photo.png', 64, 48),
            'collection_name' => 'avatars',
        ]);

        assertSuccessResponse($response, 201);
        expect($response->json('data.media.collection_name'))->toBe('avatars')
            ->and($response->json('data.media.original_name'))->toBe('photo.png')
            ->and($response->json('data.media.uploaded_by_id'))->toBe($user->id)
            ->and($response->json('data.media.model_id'))->toBe($user->id)
            ->and($response->json('data.url'))->toEndWith('.png');

        $media = Media::query()->sole();
        $meta = is_array($media->metadata) ? $media->metadata : [];
        expect($media->isOwnedBy($user->id))->toBeTrue()
            ->and($media->mime_type)->toBe('image/png')
            ->and($media->original_name)->toBe('photo.png')
            ->and($media->processing_status->value)->toBe('processed')
            ->and($media->processed_at)->not->toBeNull()
            ->and($meta)->not->toHaveKey('original_name')
            ->and($meta['width'] ?? null)->toBeInt()
            ->and($meta['width'] ?? 0)->toBeGreaterThan(0)
            ->and($meta['height'] ?? null)->toBeInt()
            ->and($meta['height'] ?? 0)->toBeGreaterThan(0);

        Storage::disk($media->disk)->assertExists($media->getPath() ?? '');
        Event::assertDispatched(fn (MediaHasBeenAdded $event): bool => $event->media->is($media));
    });

    it('assigns increasing order columns to sequential uploads in one collection', function (): void {
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        foreach (['first.png', 'second.png', 'third.png'] as $filename) {
            $file = UploadedFile::fake()->image($filename, 32, 32);

            assertSuccessResponse($this->post('/api/v1/media', ['file' => $file]), 201);
        }

        expect(Media::query()->orderBy('order_column')->pluck('order_column')->all())
            ->toBe([1, 2, 3]);
    });

    it('omits internal fields from upload, show and list responses', function (): void {
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $upload = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->image('photo.png', 64, 48),
        ]);

        assertSuccessResponse($upload, 201);

        $id = $upload->json('data.media.id');
        throw_unless(is_string($id), RuntimeException::class, 'Upload did not return a media id.');

        $show = $this->getJson("/api/v1/media/{$id}");
        assertSuccessResponse($show, 200);

        $list = $this->getJson('/api/v1/media');
        assertSuccessResponse($list, 200);

        expect($upload->json('data.media'))->toBeArray()
            ->not->toHaveKey('processing_error')
            ->not->toHaveKey('fallback_path')
            ->and($show->json('data'))->toBeArray()->not->toHaveKey('processing_error')->not->toHaveKey('fallback_path');

        $listed = $list->json('data');
        throw_unless(is_array($listed) && $listed !== [], RuntimeException::class, 'List response was empty.');

        expect($listed[0])->toBeArray()
            ->not->toHaveKey('processing_error')
            ->not->toHaveKey('fallback_path');
    });

    it('preserves the source format of decodable still images', function (): void {
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $file = UploadedFile::fake()->image('shot.jpg', 100, 80);

        $response = $this->post('/api/v1/media', [
            'file' => $file,
        ]);

        assertSuccessResponse($response, 201);
        $media = Media::query()->sole();
        $storedBytes = (string) Storage::disk($media->disk)->get($media->getPath() ?? '');
        expect($media->mime_type)->toBe('image/jpeg')
            ->and($media->getPath() ?? '')->toEndWith('.jpg')
            ->and(getimagesizefromstring($storedBytes))->toMatchArray(['mime' => 'image/jpeg', 0 => 100, 1 => 80]);
    });

    it('strips EXIF metadata from stored still images', function (string $driver): void {
        if ($driver === 'imagick' && ! extension_loaded('imagick')) {
            $this->markTestSkipped('Imagick is not installed.');
        }

        config(['images.default' => $driver]);
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $jpeg = (string) UploadedFile::fake()->image('shot.jpg', 100, 80)->getContent();
        $exifPayload = "Exif\x00\x00FAKEGPSDATA";
        $exifSegment = "\xFF\xE1".pack('n', strlen($exifPayload) + 2).$exifPayload;
        $withExif = substr_replace($jpeg, $exifSegment, 2, 0);
        $file = UploadedFile::fake()->createWithContent('shot.jpg', $withExif);

        $response = $this->post('/api/v1/media', [
            'file' => $file,
        ]);

        assertSuccessResponse($response, 201);
        $media = Media::query()->sole();
        $storedBytes = (string) Storage::disk($media->disk)->get($media->getPath() ?? '');
        expect($storedBytes)->not->toContain('Exif')
            ->and($storedBytes)->not->toContain('FAKEGPSDATA')
            ->and(getimagesizefromstring($storedBytes))->toMatchArray(['mime' => 'image/jpeg', 0 => 100, 1 => 80]);
    })->with(['gd', 'imagick']);

    it('rate limits uploads with the media-upload limiter', function (): void {
        config(['rate-limiting.media_upload.limit' => 1]);
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $first = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->image('one.jpg', 10, 10),
        ]);
        $second = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->image('two.jpg', 10, 10),
        ]);

        assertSuccessResponse($first, 201);
        assertProblemResponse($second, 429, 'rate-limit-exceeded');
    });

    it('stores non-image files untouched when their extension is allowed', function (): void {
        config(['media.limits.allowed_extensions' => ['pdf']]);
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $response = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->createWithContent('doc.pdf', "%PDF-1.4\nfake pdf body\n%%EOF"),
        ]);

        assertSuccessResponse($response, 201);
        $media = Media::query()->sole();
        expect($media->mime_type)->toBe('application/pdf')
            ->and($media->getPath() ?? '')->toEndWith('.pdf')
            ->and($media->original_name)->toBe('doc.pdf')
            ->and($media->metadata)->not->toHaveKey('original_name');
        Storage::disk($media->disk)->assertExists($media->getPath() ?? '');
    });

    it('stores private uploads off the public disk', function (): void {
        config(['media.limits.allowed_extensions' => ['pdf']]);
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $response = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->createWithContent('contracts.pdf', "%PDF-1.4\nfake pdf body\n%%EOF"),
        ]);

        assertSuccessResponse($response, 201);

        $media = Media::query()->sole();

        expect($media->disk)->toBe('local')
            ->and($media->getUrl())->toBeNull();

        Storage::disk('local')->assertExists($media->getPath() ?? '');
        Storage::disk('public')->assertMissing($media->getPath() ?? '');
    });

    it('rejects invalid collection names', function (string $collection): void {
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $response = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->image('photo.png', 32, 32),
            'collection_name' => $collection,
        ]);

        assertProblemResponse($response, 422, 'validation');
        $response->assertJsonValidationErrors(['collection_name']);
    })->with([
        'with space' => 'my collection',
        'symbol' => 'col!ect',
    ]);

    it('defaults the collection name', function (): void {
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $response = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->image('doc.png', 16, 16),
        ]);

        assertSuccessResponse($response, 201);
        expect($response->json('data.media.collection_name'))->toBe('default');
    });

    it('rejects executable extensions', function (string $filename): void {
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $response = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->create($filename, 10),
        ]);

        assertProblemResponse($response, 422, 'validation');
        $response->assertJsonValidationErrors(['file']);
    })->with([
        'script' => 'malware.exe',
        'double' => 'shell.php.txt',
    ]);

    it('accepts non-image files by default when no allowlist is configured', function (): void {
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $response = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->create('notes.txt', 10, 'text/plain'),
        ]);

        assertSuccessResponse($response, 201);
    });

    it('rejects extensions outside the global allowlist', function (): void {
        config(['media.limits.allowed_extensions' => ['png', 'jpg']]);
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $response = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->create('notes.txt', 10, 'text/plain'),
        ]);

        assertProblemResponse($response, 422, 'validation');
        $response->assertJsonValidationErrors(['file']);
    });

    it('checksums the stored bytes', function (): void {
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $response = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->createWithContent('doc.pdf', "%PDF-1.4\nfake pdf body\n%%EOF"),
        ]);

        assertSuccessResponse($response, 201);

        $media = Media::query()->sole();
        $stored = Storage::disk($media->disk)->get($media->getPath() ?? '');

        expect($media->sha256)->toBe(hash('sha256', (string) $stored));
    });

    it('rejects a custom namer collision instead of overwriting', function (): void {
        config(['media.storage.file_namer' => ConstantFileNamer::class]);
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $first = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->createWithContent('one.pdf', "%PDF-1.4\nfake pdf body\n%%EOF"),
        ]);

        assertSuccessResponse($first, 201);

        $second = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->createWithContent('two.pdf', "%PDF-1.4\nfake pdf body\n%%EOF"),
        ]);

        assertProblemResponse($second, 400);
    });

    it('rejects files above the size limit', function (): void {
        config(['media.limits.max_file_size' => 2048 * 1024]);
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $response = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->create('huge.png', 3000, 'image/png'),
        ]);

        assertProblemResponse($response, 422, 'validation');
        $response->assertJsonValidationErrors(['file']);
    });

    it('rejects unmeasurable images when a generator can decode them', function (): void {
        config(['media.image_generators' => [SupportingImageGeneratorFake::class]]);
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $response = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->createWithContent('photo.heic', heicUploadBytes()),
        ]);

        assertProblemResponse($response, 400, 'invalid-request-payload');
        expect($response->json('detail'))->toBe(__('validation.media_dimensions_exceeded'))
            ->and(Media::query()->count())->toBe(0);
    });

    it('stores unmeasurable images raw when no generator can decode them', function (): void {
        config(['images.default' => 'gd']);
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $response = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->createWithContent('photo.heic', heicUploadBytes()),
        ]);

        assertSuccessResponse($response, 201);
        expect(Media::query()->sole()->mime_type)->toBe('image/heic');
    });

    it('rejects unauthenticated requests', function (): void {
        $this->postJson('/api/v1/media')->assertUnauthorized();
    });

    it('rejects users without the create permission', function (): void {
        loginAsUser();

        $response = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->create('photo.png', 10, 'image/png'),
        ]);

        assertProblemResponse($response, 403);
    });
});

describe('non-image uploads', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        ensurePermissionExists(PermissionEnum::MediaCreate->value);
        config(['media.queue.conversions_by_default' => false]);
    });

    it('stores an audio upload without derivatives and deletes it', function (): void {
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $response = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->createWithContent('sample.mp3', audioUploadBytes()),
        ]);

        assertSuccessResponse($response, 201);
        expect($response->json('data.media.type'))->toBe('audio');

        $media = Media::query()->sole();
        $path = $media->getPath();

        expect($media->processing_status->value)->toBe('processed')
            ->and(collect(is_array($media->generated_conversions) ? $media->generated_conversions : [])->filter(fn ($g): bool => (bool) $g)->count())->toBe(0)
            ->and($path)->toBeString();

        Storage::disk($media->disk)->assertExists($path ?? '');

        assertSuccessResponse($this->deleteJson("/api/v1/media/{$media->id}"), 200);

        expect(Media::query()->whereKey($media->id)->exists())->toBeFalse();
        Storage::disk($media->disk)->assertMissing($path ?? '');
    });

    it('stores a video upload without derivatives and deletes it', function (): void {
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $response = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->createWithContent('sample.mp4', videoUploadBytes()),
        ]);

        assertSuccessResponse($response, 201);
        expect($response->json('data.media.type'))->toBe('video');

        $media = Media::query()->sole();
        $path = $media->getPath();

        expect($media->processing_status->value)->toBe('processed')
            ->and(collect(is_array($media->generated_conversions) ? $media->generated_conversions : [])->filter(fn ($g): bool => (bool) $g)->count())->toBe(0)
            ->and($path)->toBeString();

        Storage::disk($media->disk)->assertExists($path ?? '');

        assertSuccessResponse($this->deleteJson("/api/v1/media/{$media->id}"), 200);

        expect(Media::query()->whereKey($media->id)->exists())->toBeFalse();
        Storage::disk($media->disk)->assertMissing($path ?? '');
    });

    it('rejects an audio upload above its type limit', function (): void {
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);
        config(['media.limits.max_file_size_by_type' => ['audio' => 1]]);

        $response = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->createWithContent('too-big.mp3', audioUploadBytes(2048)),
        ]);

        assertProblemResponse($response, 422, 'validation');
        $response->assertJsonValidationErrors(['file']);
        expect(Media::query()->count())->toBe(0);
    });

    it('rejects a video upload above its type limit', function (): void {
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);
        config(['media.limits.max_file_size_by_type' => ['video' => 1]]);

        $response = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->createWithContent('too-big.mp4', videoUploadBytes(2048)),
        ]);

        assertProblemResponse($response, 422, 'validation');
        $response->assertJsonValidationErrors(['file']);
        expect(Media::query()->count())->toBe(0);
    });
});

/**
 * Minimal MP3 bytes: an ID3 header, a frame sync and silent padding.
 */
function audioUploadBytes(int $padding = 200): string
{
    return "ID3\x04\x00\x00\x00\x00\x00\x00\xFF\xFB\x90\x64".str_repeat("\x00", $padding);
}

/**
 * Minimal MP4 bytes: a single ftyp box.
 */
function videoUploadBytes(int $padding = 200): string
{
    return pack('N', 24).'ftypisom'.pack('N', 512).'isomiso2'.str_repeat("\x00", $padding);
}

/**
 * Minimal HEIC container: one ftyp box that content sniffing recognizes.
 */
function heicUploadBytes(): string
{
    return "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic";
}
