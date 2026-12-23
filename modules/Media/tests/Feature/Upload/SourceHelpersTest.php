<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Media\Concerns\InteractsWithMedia;
use Modules\Media\Support\Downloaders\HostResolver;
use Modules\Media\Tests\Feature\Support\FakeHostResolver;

describe('Media from helpers', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        app()->instance(HostResolver::class, new FakeHostResolver(['example.com' => ['93.184.216.34']]));
    });

    it('adds media from string', function (): void {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model
        {
            use InteractsWithMedia;
        });
        $owner->setAttribute('id', (string) Str::ulid());
        $owner->exists = true;
        DB::table('users')->insert([
            'id'         => $owner->getKey(),
            'name'       => 'Test',
            'email'      => 'test-'.uniqid().'@example.com',
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $media = $owner->addMediaFromString('hello world', 'hello.txt')->toMediaCollection('documents');

        expect($media->original_name)->toBe('hello.txt')
            ->and(Storage::disk($media->disk)->exists($media->getPath() ?? ''))->toBeTrue();
    });

    it('rejects string content larger than every configured limit before writing it', function (): void {
        config(['media.limits.max_file_size' => 1024, 'media.limits.max_file_size_by_type' => []]);
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model
        {
            use InteractsWithMedia;
        });
        $owner->setAttribute('id', (string) Str::ulid());
        $owner->exists = true;

        expect(fn (): mixed => $owner->addMediaFromString(str_repeat('a', 4096), 'large.txt'))
            ->toThrow(InvalidArgumentException::class);
    });

    it('stops copying an oversized disk source at the configured cap', function (): void {
        config(['media.limits.max_file_size' => 1024, 'media.limits.max_file_size_by_type' => []]);
        Storage::disk('local')->put('large.bin', str_repeat('a', 64 * 1024));
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model
        {
            use InteractsWithMedia;
        });
        $owner->setAttribute('id', (string) Str::ulid());
        $owner->exists = true;

        expect(fn (): mixed => $owner->addMediaFromDisk('large.bin', 'local'))
            ->toThrow(InvalidArgumentException::class);
    });

    it('stops copying an oversized stream at the configured cap', function (): void {
        config(['media.limits.max_file_size' => 1024, 'media.limits.max_file_size_by_type' => []]);
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model
        {
            use InteractsWithMedia;
        });
        $owner->setAttribute('id', (string) Str::ulid());
        $owner->exists = true;

        $stream = fopen('php://temp', 'r+b');
        throw_unless(is_resource($stream), RuntimeException::class, 'Could not open a temp stream.');
        fwrite($stream, str_repeat('a', 64 * 1024));
        rewind($stream);

        try {
            expect(fn (): mixed => $owner->addMediaFromStream($stream, 'large.txt'))
                ->toThrow(InvalidArgumentException::class);
        } finally {
            fclose($stream);
        }
    });

    it('uses usingFileName and sanitizingFileName', function (): void {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model
        {
            use InteractsWithMedia;
        });
        $owner->setAttribute('id', (string) Str::ulid());
        $owner->exists = true;
        DB::table('users')->insert([
            'id'         => $owner->getKey(),
            'name'       => 'Test2',
            'email'      => 'test2-'.uniqid().'@example.com',
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $file = UploadedFile::fake()->image('photo.jpg', 50, 50);
        $media = $owner->addMedia($file)
            ->usingFileName('custom.jpg')
            ->sanitizingFileName(fn (string $name): string => 'sanitized-'.$name)
            ->withCustomProperties(['alt' => 'test'])
            ->withManipulations(['filter' => 'grayscale'])
            ->toMediaCollection('default');

        expect($media->custom_properties)->toBeArray()
            ->and($media->custom_properties['alt'] ?? null)->toBe('test')
            ->and(is_array($media->custom_properties['manipulations'] ?? null) ? $media->custom_properties['manipulations']['filter'] : null)->toBe('grayscale')
            ->and(Storage::disk($media->disk)->exists($media->getPath() ?? ''))->toBeTrue();
    });

    it('preservingOriginal skips image processing', function (): void {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model
        {
            use InteractsWithMedia;
        });
        $owner->setAttribute('id', (string) Str::ulid());
        $owner->exists = true;
        DB::table('users')->insert([
            'id'         => $owner->getKey(),
            'name'       => 'Test3',
            'email'      => 'test3-'.uniqid().'@example.com',
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $file = UploadedFile::fake()->image('photo.jpg', 100, 100);
        $media = $owner->addMedia($file)->preservingOriginal()->toMediaCollection('default');

        // Preserving original should keep original mime (image/jpeg) not convert to webp
        expect($media->mime_type)->toBe('image/jpeg');
    });

    it('adds media from url', function (): void {
        $jpeg = (string) UploadedFile::fake()->image('seed.jpg', 20, 20)->getContent();

        Http::fake([
            'https://example.com/image.jpg' => Http::response($jpeg, 200, ['Content-Type' => 'image/jpeg']),
        ]);

        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model
        {
            use InteractsWithMedia;
        });
        $owner->setAttribute('id', (string) Str::ulid());
        $owner->exists = true;
        DB::table('users')->insert([
            'id'         => $owner->getKey(),
            'name'       => 'Test4',
            'email'      => 'test4-'.uniqid().'@example.com',
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $media = $owner->addMediaFromUrl('https://example.com/image.jpg')->toMediaCollection('default');

        expect($media->original_name)->toBe('image.jpg');
    });
});
