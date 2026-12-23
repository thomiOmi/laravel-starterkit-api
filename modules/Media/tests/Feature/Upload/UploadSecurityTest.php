<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Actions\UploadMediaAction;
use Modules\Media\Models\Media;
use Modules\Media\Support\MediaManager;
use Modules\Media\Support\Scanners\MediaScanner;
use Modules\Media\Support\StorageOptions;
use Modules\Media\Tests\Feature\Support\EvilPhpFileNamerFake;
use Modules\Media\Tests\Feature\Support\RejectingMediaScannerStub;
use Modules\Media\Tests\Feature\Support\TakenNameFileNamerFake;

covers(UploadMediaAction::class);

describe('Media hardening', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        ensurePermissionExists(PermissionEnum::MediaCreate->value);
    });

    describe('content-based mime validation', function (): void {
        it('rejects executable bytes renamed to an image extension', function (): void {
            $user = loginAsUser();
            $user->givePermissionTo(PermissionEnum::MediaCreate->value);

            $response = $this->post('/api/v1/media', [
                'file'            => UploadedFile::fake()->createWithContent('photo.png', '<?php echo "pwned"; ?>'),
                'collection_name' => 'avatars',
            ]);

            assertProblemResponse($response, 422, 'validation');
            $response->assertJsonValidationErrors(['file']);
            expect(Media::query()->count())->toBe(0);
        });

        it('rejects plain text bytes with an image extension', function (): void {
            $user = loginAsUser();
            $user->givePermissionTo(PermissionEnum::MediaCreate->value);

            $response = $this->post('/api/v1/media', [
                'file' => UploadedFile::fake()->createWithContent('photo.jpg', 'just some text, not an image'),
            ]);

            assertProblemResponse($response, 422, 'validation');
            $response->assertJsonValidationErrors(['file']);
            expect(Media::query()->count())->toBe(0);
        });

        it('rejects spoofed content on the programmatic path', function (): void {
            $user = loginAsUser();

            expect(fn (): mixed => $user->addMedia(UploadedFile::fake()->createWithContent('photo.png', '<?php echo "pwned"; ?>'))->toMediaCollection('avatars'))
                ->toThrow(InvalidArgumentException::class)
                ->and(Media::query()->count())->toBe(0);
        });
    });

    describe('image dimension limits', function (): void {
        it('rejects images wider than the configured maximum', function (): void {
            config(['media.limits.image.max_width' => 10]);
            $user = loginAsUser();
            $user->givePermissionTo(PermissionEnum::MediaCreate->value);

            $response = $this->post('/api/v1/media', [
                'file'            => UploadedFile::fake()->image('photo.jpg', 64, 48),
                'collection_name' => 'avatars',
            ]);

            assertProblemResponse($response, 422, 'validation');
            $response->assertJsonValidationErrors(['file']);
            expect(Media::query()->count())->toBe(0);
        });

        it('rejects images taller than the configured maximum', function (): void {
            config(['media.limits.image.max_height' => 10]);
            $user = loginAsUser();
            $user->givePermissionTo(PermissionEnum::MediaCreate->value);

            $response = $this->post('/api/v1/media', [
                'file'            => UploadedFile::fake()->image('photo.jpg', 48, 64),
                'collection_name' => 'avatars',
            ]);

            assertProblemResponse($response, 422, 'validation');
            $response->assertJsonValidationErrors(['file']);
            expect(Media::query()->count())->toBe(0);
        });

        it('rejects images exceeding the pixel budget', function (): void {
            config(['media.limits.image.max_pixels' => 100]);
            $user = loginAsUser();

            expect(fn (): mixed => $user->addMedia(UploadedFile::fake()->image('photo.jpg', 64, 48))->toMediaCollection('avatars'))
                ->toThrow(InvalidArgumentException::class, 'dimensions')
                ->and(Media::query()->count())->toBe(0);
        });
    });

    describe('private and public storage alignment', function (): void {
        it('refuses private media forced onto the public disk', function (): void {
            $user = loginAsUser();

            expect(fn (): mixed => $user->addMedia(UploadedFile::fake()->createWithContent('notes.txt', 'hello world'))->withDisk('public')->toMediaCollection('default'))
                ->toThrow(RuntimeException::class)
                ->and(Media::query()->count())->toBe(0);
        });

        it('refuses public media forced onto the private disk', function (): void {
            $user = loginAsUser();

            expect(fn (): mixed => $user->addMedia(UploadedFile::fake()->image('photo.jpg', 20, 20))->withDisk('local')->toMediaCollection('avatars'))
                ->toThrow(RuntimeException::class)
                ->and(Media::query()->count())->toBe(0);
        });

        it('refuses conversions pinned to the wrong visibility disk', function (): void {
            $user = loginAsUser();

            expect(fn (): mixed => $user->addMedia(UploadedFile::fake()->createWithContent('notes.txt', 'hello world'))->storingConversionsOnDisk('public')->toMediaCollection('default'))
                ->toThrow(RuntimeException::class)
                ->and(Media::query()->count())->toBe(0);
        });

        it('refuses private media when the configured conversions disk is public', function (): void {
            config(['media.storage.conversions_disk' => 'public']);
            $user = loginAsUser();

            expect(fn (): mixed => $user->addMedia(UploadedFile::fake()->createWithContent('notes.txt', 'hello world'))->toMediaCollection('default'))
                ->toThrow(RuntimeException::class)
                ->and(Media::query()->count())->toBe(0)
                ->and(Storage::disk('local')->allFiles())->toBeEmpty();
        });

        it('refuses private processed images when the configured conversions disk is public', function (): void {
            config(['media.storage.conversions_disk' => 'public']);
            $user = loginAsUser();

            expect(fn (): mixed => $user->addMedia(UploadedFile::fake()->image('photo.jpg', 20, 20))->toMediaCollection('default'))
                ->toThrow(RuntimeException::class)
                ->and(Media::query()->count())->toBe(0)
                ->and(Storage::disk('local')->allFiles())->toBeEmpty();
        });

        it('refuses public media when the configured conversions disk is private', function (): void {
            config(['media.storage.conversions_disk' => 'local']);
            $user = loginAsUser();

            expect(fn (): mixed => $user->addMedia(UploadedFile::fake()->image('photo.jpg', 20, 20))->toMediaCollection('avatars'))
                ->toThrow(RuntimeException::class)
                ->and(Media::query()->count())->toBe(0)
                ->and(Storage::disk('public')->allFiles())->toBeEmpty();
        });

        it('refuses unknown disks', function (): void {
            $user = loginAsUser();

            expect(fn (): mixed => $user->addMedia(UploadedFile::fake()->createWithContent('notes.txt', 'hello world'))->withDisk('nope')->toMediaCollection('default'))
                ->toThrow(RuntimeException::class)
                ->and(Media::query()->count())->toBe(0);
        });

        it('ignores visibility overrides smuggled through custom headers', function (): void {
            $user = loginAsUser();

            $media = $user->addMedia(UploadedFile::fake()->createWithContent('notes.txt', 'hello world'))
                ->addCustomHeaders(['visibility' => 'public'])
                ->toMediaCollection('default');

            expect($media->disk)->toBe('local')
                ->and($media->visibility->value)->toBe('private')
                ->and(StorageOptions::forVisibility('private', ['visibility' => 'public'])['visibility'] ?? null)->toBe('private');
        });
    });

    describe('malware scanning hook', function (): void {
        it('answers 503 instead of a generic error when the scanner is unavailable outside local', function (): void {
            $this->app->instance('env', 'staging');
            $this->app->forgetInstance(MediaManager::class);

            $user = loginAsUser();
            $user->givePermissionTo(PermissionEnum::MediaCreate->value);

            $response = $this->post('/api/v1/media', [
                'file'            => UploadedFile::fake()->image('photo.jpg', 20, 20),
                'collection_name' => 'avatars',
            ]);

            assertProblemResponse($response, 503);
            expect(Media::query()->count())->toBe(0);
        });

        it('rejects uploads flagged by the configured scanner without storing anything', function (): void {
            app()->instance(MediaScanner::class, new RejectingMediaScannerStub);
            $user = loginAsUser();
            $user->givePermissionTo(PermissionEnum::MediaCreate->value);

            $response = $this->post('/api/v1/media', [
                'file'            => UploadedFile::fake()->image('photo.jpg', 20, 20),
                'collection_name' => 'avatars',
            ]);

            assertProblemResponse($response, 422, 'validation');
            expect(Media::query()->count())->toBe(0)
                ->and(Storage::disk('public')->allFiles())->toBeEmpty();
        });
    });

    describe('partial storage failures', function (): void {
        it('removes the processed file when the namer collides after storing', function (): void {
            config(['media.storage.file_namer' => TakenNameFileNamerFake::class]);
            $user = loginAsUser();
            $user->givePermissionTo(PermissionEnum::MediaCreate->value);
            Storage::disk('public')->put('avatars/taken.webp', 'taken');

            $response = $this->post('/api/v1/media', [
                'file'            => UploadedFile::fake()->image('photo.jpg', 20, 20),
                'collection_name' => 'avatars',
            ]);

            assertProblemResponse($response, 422, 'validation');
            expect(Media::query()->count())->toBe(0)
                ->and(Storage::disk('public')->allFiles('avatars'))->toBe(['avatars/taken.webp']);
        });

        it('removes the processed file when the stored size cannot be read', function (): void {
            $disk = Mockery::mock(Storage::disk('local'))->makePartial();
            $disk->shouldReceive('size')->andThrow(new RuntimeException('disk unavailable'));
            Storage::set('local', $disk);

            $user = loginAsUser();

            expect(fn (): mixed => $user->addMedia(UploadedFile::fake()->image('photo.jpg', 20, 20))->toMediaCollection('default'))
                ->toThrow(RuntimeException::class, 'disk unavailable')
                ->and(Media::query()->count())->toBe(0)
                ->and(Storage::disk('local')->allFiles())->toBeEmpty();
        });

        it('removes the raw file when the database write fails validation after storing', function (): void {
            config(['media.storage.file_namer' => EvilPhpFileNamerFake::class]);
            config(['media.limits.allowed_extensions' => ['txt']]);
            $user = loginAsUser();
            $user->givePermissionTo(PermissionEnum::MediaCreate->value);

            $response = $this->post('/api/v1/media', [
                'file' => UploadedFile::fake()->createWithContent('notes.txt', 'hello world'),
            ]);

            assertProblemResponse($response, 422, 'validation');
            expect(Media::query()->count())->toBe(0);
            Storage::disk('local')->assertMissing('default/evil.php');
        });
    });

    describe('mass assignment', function (): void {
        it('rejects sensitive attributes in mass assignment', function (): void {
            expect(fn (): Media => new Media([
                'name'                  => 'hero',
                'file_name'             => 'hero.png',
                'disk'                  => 'public',
                'visibility'            => 'public',
                'model_type'            => 'App\\Models\\User',
                'model_id'              => 'someone-else',
                'sha256'                => str_repeat('a', 64),
                'generated_conversions' => ['thumb' => true],
            ]))->toThrow(MassAssignmentException::class, 'to allow mass assignment on [Modules\\Media\\Models\\Media]');
        });
    });
});
