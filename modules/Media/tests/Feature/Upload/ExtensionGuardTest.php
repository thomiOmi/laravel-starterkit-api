<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Media\Concerns\InteractsWithMedia;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\MediaCollections\File;
use Modules\Media\Support\Guards\DisallowedExtensions;
use Modules\Media\Tests\Feature\Support\EvilPhpFileNamerFake;

covers(DisallowedExtensions::class);

describe('Media extension guard', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        ensurePermissionExists(PermissionEnum::MediaCreate->value);
    });

    it('detects disallowed segments in every part of the file name', function (): void {
        expect(DisallowedExtensions::contains('shell.php.jpg'))->toBeTrue()
            ->and(DisallowedExtensions::contains('photo.JPG'))->toBeFalse()
            ->and(DisallowedExtensions::contains('archive.SVG'))->toBeTrue()
            ->and(DisallowedExtensions::contains('.htaccess'))->toBeTrue()
            ->and(DisallowedExtensions::contains('app.jsp'))->toBeTrue()
            ->and(DisallowedExtensions::contains('run.cgi'))->toBeTrue()
            ->and(DisallowedExtensions::contains('noextension'))->toBeFalse()
            ->and(DisallowedExtensions::contains('photo.webp'))->toBeFalse();
    });

    it('falls back to the static default when the config key is missing', function (): void {
        config()->offsetUnset('media.limits.disallowed_extensions');

        expect(DisallowedExtensions::contains('shell.php.jpg'))->toBeTrue()
            ->and(DisallowedExtensions::contains('photo.webp'))->toBeFalse();
    });

    it('rejects double extensions over http with a validation error', function (): void {
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $response = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->image('shell.php.jpg', 32, 32),
        ]);

        assertProblemResponse($response, 422, 'validation');
        $response->assertJsonValidationErrors(['file']);
    });

    it('rejects files the target collection does not accept', function (): void {
        config(['media.limits.allowed_extensions' => ['pdf']]);
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $response = $this->post('/api/v1/media', [
            'file'            => UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf'),
            'collection_name' => 'avatars',
        ]);

        assertProblemResponse($response, 422);
    });

    it('rejects programmatically attached files the collection refuses', function (): void {
        $user = loginAsUser();

        expect(fn (): mixed => $user->addMedia(UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf'))->toMediaCollection('avatars'))
            ->toThrow(InvalidArgumentException::class);
    });

    it('honours a collection acceptsFile callback', function (): void {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaCollections(): void
            {
                $this->addMediaCollection('docs')->acceptsFile(fn (File $candidate): bool => false);
            }
        });

        $owner->setAttribute('id', (string) Str::ulid());
        $owner->exists = true;

        expect(fn (): mixed => $owner->addMedia(UploadedFile::fake()->createWithContent('doc.pdf', "%PDF-1.4\nbody\n%%EOF"))->toMediaCollection('docs'))
            ->toThrow(InvalidArgumentException::class);
    });

    it('passes a file value object with the detected mime type to the acceptsFile callback', function (): void {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaCollections(): void
            {
                $this->addMediaCollection('docs')->acceptsFile(
                    fn (File $candidate): bool => $candidate->mimeType === 'application/pdf',
                );
            }
        });

        $owner->setAttribute('id', (string) Str::ulid());
        $owner->exists = true;

        $accepted = $owner->addMedia(UploadedFile::fake()->createWithContent('doc.pdf', "%PDF-1.4\nbody\n%%EOF"))
            ->toMediaCollection('docs');

        expect(pathinfo($accepted->original_name ?? '', PATHINFO_EXTENSION))->toBe('pdf')
            ->and(fn (): mixed => $owner->addMedia(UploadedFile::fake()->createWithContent('note.txt', 'hello world'))->toMediaCollection('docs'))->toThrow(InvalidArgumentException::class);
    });

    it('honours a collection acceptsExtensions list', function (): void {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaCollections(): void
            {
                $this->addMediaCollection('docs')->acceptsExtensions(['PDF']);
            }
        });

        $owner->setAttribute('id', (string) Str::ulid());
        $owner->exists = true;

        $media = $owner->addMedia(UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf'))->toMediaCollection('docs');

        expect($media->file_name)->toEndWith('.pdf')
            ->and(fn (): mixed => $owner->addMedia(UploadedFile::fake()->image('photo.jpg', 20, 20))->toMediaCollection('docs'))->toThrow(InvalidArgumentException::class);
    });

    it('rejects a custom namer that produces an executable name and removes the file', function (): void {
        config(['media.storage.file_namer' => EvilPhpFileNamerFake::class]);
        config(['media.limits.allowed_extensions' => ['pdf']]);
        $user = loginAsUser();
        $user->givePermissionTo(PermissionEnum::MediaCreate->value);

        $response = $this->post('/api/v1/media', [
            'file' => UploadedFile::fake()->create('doc.pdf', 10, 'application/pdf'),
        ]);

        assertProblemResponse($response, 422, 'validation');
        Storage::disk('public')->assertMissing('default/evil.php');
    });
});
