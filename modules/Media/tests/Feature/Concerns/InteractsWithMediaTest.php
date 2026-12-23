<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Media\Concerns\InteractsWithMedia;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Database\Factories\MediaFactory;
use Modules\Media\Models\Media;

covers(InteractsWithMedia::class);

describe('InteractsWithMedia', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
    });

    it('provides media relationship and collection helpers', function (): void {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model
        {
            use InteractsWithMedia;
        });

        $owner->setAttribute('id', (string) Str::ulid());
        $owner->exists = true;

        // Create media via factory forModel
        $media = MediaFactory::new()->forModel($owner, 'avatars')->createOne([
            'order_column' => 1,
        ]);
        MediaFactory::new()->forModel($owner, 'avatars')->createOne([
            'order_column' => 2,
        ]);
        MediaFactory::new()->forModel($owner, 'documents')->createOne();

        expect($owner->getMedia('avatars'))->toHaveCount(2)
            ->and($owner->getMedia('avatars')->pluck('order_column')->all())->toBe([1, 2])
            ->and($owner->getFirstMedia('avatars')?->id)->toBe($media->id)
            ->and($owner->getMedia('documents'))->toHaveCount(1)
            ->and($owner->getMedia('missing'))->toBeEmpty()
            ->and($owner->getFirstMedia('missing'))->toBeNull();
    });

    it('adds media via pending builder', function (): void {
        Storage::fake('public');
        Storage::fake('local');

        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model
        {
            use InteractsWithMedia;
        });

        $ownerId = (string) Str::ulid();
        $owner->setAttribute('id', $ownerId);
        $owner->exists = true;

        // Ensure owner exists in DB for FK-like association (users table)
        DB::table('users')->insert([
            'id'         => $ownerId,
            'name'       => 'Test',
            'email'      => 'test-'.uniqid().'@example.com',
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $file = UploadedFile::fake()->image('photo.jpg', 100, 100);

        $media = $owner->addMedia($file)
            ->usingName('custom-name.jpg')
            ->withCustomProperties(['alt' => 'Test'])
            ->toMediaCollection('avatars');

        expect($media->model_type)->toBe($owner->getMorphClass())
            ->and($media->model_id)->toBe($ownerId)
            ->and($media->collection_name)->toBe('avatars')
            ->and($media->name)->toBe('custom-name.jpg')
            ->and($media->original_name)->toBe('photo.jpg')
            ->and($media->custom_properties)->toMatchArray(['alt' => 'Test']);

        Storage::disk($media->disk)->assertExists($media->getPath() ?? '');
    });

    it('returns url helpers', function (): void {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model
        {
            use InteractsWithMedia;
        });

        $owner->setAttribute('id', (string) Str::ulid());
        $owner->exists = true;

        $public = MediaFactory::new()->forModel($owner, 'avatars')->public()->createOne();
        Storage::disk('public')->put($public->getPath() ?? '', 'content');

        $private = MediaFactory::new()->forModel($owner, 'documents')->createOne();
        Storage::disk('public')->put($private->getPath() ?? '', 'content');

        expect($owner->getFirstMediaUrl('avatars'))->toBe(Storage::disk('public')->url($public->getPath() ?? ''))
            ->and($owner->getFirstMediaUrl('documents'))->toBeNull()
            ->and($owner->getFirstMediaSignedUrl('documents'))->toContain('/api/v1/media/')
            ->and($owner->getFirstMediaSignedUrl('missing'))->toBeNull();
    });

    it('clears a media collection', function (): void {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model
        {
            use InteractsWithMedia;
        });

        $owner->setAttribute('id', (string) Str::ulid());
        $owner->exists = true;

        MediaFactory::new()->forModel($owner, 'avatars')->count(2)->create();
        MediaFactory::new()->forModel($owner, 'documents')->createOne();

        $deleted = $owner->clearMediaCollection('avatars');

        expect($deleted)->toBe(2)
            ->and($owner->getMedia('avatars'))->toBeEmpty()
            ->and($owner->getMedia('documents'))->toHaveCount(1);
    });
});

describe('media phase 3 sources and trait behavior', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        Storage::fake('s3');
        config(['media.queue.conversions_by_default' => false]);
    });

    function phase3Owner(bool $persist = true): Model&HasMedia
    {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaCollections(): void
            {
                $this->addMediaCollection('avatars')->visibility('public');
                $this->addMediaCollection('gallery')
                    ->useFallbackUrl('https://cdn.example.test/base.webp')
                    ->useFallbackUrl('https://cdn.example.test/thumb.webp', 'thumb')
                    ->useFallbackPath('/fallbacks/base.webp')
                    ->useFallbackPath('/fallbacks/thumb.webp', 'thumb');
                $this->addMediaCollection('private-misaligned')
                    ->visibility('private')
                    ->storeConversionsOnDisk('public');
                $this->addMediaCollection('remote')
                    ->useDisk('s3')
                    ->storeConversionsOnDisk('s3');
            }

            public function registerMediaConversions(?Media $media = null): void
            {
                $this->addMediaConversion('thumb')->width(32)->performOnCollections(['gallery', 'remote']);
            }
        });

        $owner->setAttribute('id', (string) Str::ulid());
        $owner->setAttribute('name', 'Phase3');
        $owner->setAttribute('email', 'phase3-'.uniqid().'@example.com');
        $owner->setAttribute('password', bcrypt('password'));

        if ($persist) {
            $owner->exists = true;
            DB::table('users')->insert([
                'id'         => $owner->getKey(),
                'name'       => 'Phase3',
                'email'      => $owner->getAttribute('email'),
                'password'   => bcrypt('password'),
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        return $owner;
    }

    function phase3SoftOwner(): Model&HasMedia
    {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;
            use SoftDeletes;
        });

        $ownerId = (string) Str::ulid();
        $owner->setAttribute('id', $ownerId);
        $owner->exists = true;

        DB::table('users')->insert([
            'id'         => $ownerId,
            'name'       => 'Soft',
            'email'      => 'soft-'.uniqid().'@example.com',
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $owner;
    }

    it('moves a path source by default and keeps it when preserving the original', function (): void {
        $owner = phase3Owner();
        $source = tempnam(sys_get_temp_dir(), 'phase3-src-');
        file_put_contents($source, (string) UploadedFile::fake()->image('a.jpg', 20, 20)->getContent());

        $media = $owner->addMedia($source)->toMediaCollection('avatars');

        expect($media)->not->toBeNull()
            ->and(is_file($source))->toBeFalse();

        $kept = tempnam(sys_get_temp_dir(), 'phase3-keep-');
        file_put_contents($kept, (string) UploadedFile::fake()->image('b.jpg', 20, 20)->getContent());

        $owner->copyMedia($kept)->toMediaCollection('avatars');

        expect(is_file($kept))->toBeTrue();
        File::delete($kept);
    });

    it('copies from a disk and deletes the disk source unless preserving', function (): void {
        $owner = phase3Owner();
        Storage::disk('local')->put('incoming/photo.jpg', (string) UploadedFile::fake()->image('photo.jpg', 20, 20)->getContent());

        $media = $owner->addMediaFromDisk('incoming/photo.jpg', 'local')->toMediaCollection('avatars');

        expect($media)->not->toBeNull();
        Storage::disk('local')->assertMissing('incoming/photo.jpg');

        Storage::disk('local')->put('incoming/photo2.jpg', (string) UploadedFile::fake()->image('photo2.jpg', 20, 20)->getContent());
        $owner->addMediaFromDisk('incoming/photo2.jpg', 'local')->preservingOriginal()->toMediaCollection('avatars');
        Storage::disk('local')->assertExists('incoming/photo2.jpg');
    });

    it('adds media from base64 data and rejects disallowed mime types', function (): void {
        $owner = phase3Owner();
        $jpeg = (string) UploadedFile::fake()->image('photo.jpg', 20, 20)->getContent();

        $media = $owner->addMediaFromBase64(base64_encode($jpeg))
            ->usingFileName('from-base64.jpg')
            ->toMediaCollection('avatars');

        expect($media)->not->toBeNull()
            ->and($media->mime_type)->toBe('image/jpeg')
            ->and(fn (): mixed => $owner->addMediaFromBase64(base64_encode($jpeg), 'image/png')
                ->usingFileName('nope.jpg')
                ->toMediaCollection('avatars'))->toThrow(InvalidArgumentException::class);
    });

    it('accepts an array of allowed mime types for base64 media', function (): void {
        $owner = phase3Owner();
        $jpeg = (string) UploadedFile::fake()->image('photo.jpg', 20, 20)->getContent();

        $media = $owner->addMediaFromBase64(base64_encode($jpeg), ['image/png', 'image/jpeg'])
            ->usingFileName('from-base64-array.jpg')
            ->toMediaCollection('avatars');

        expect($media->mime_type)->toBe('image/jpeg');
    });

    it('adds media from a stream and from a string with a default filename', function (): void {
        $owner = phase3Owner();
        $jpeg = (string) UploadedFile::fake()->image('stream.jpg', 20, 20)->getContent();
        $stream = fopen('php://temp', 'r+b');
        throw_unless(is_resource($stream), RuntimeException::class, 'Could not open a temp stream.');
        fwrite($stream, $jpeg);
        rewind($stream);

        $fromStream = $owner->addMediaFromStream($stream, 'stream.jpg')->toMediaCollection('avatars');
        fclose($stream);

        $fromString = $owner->addMediaFromString('plain text content')->toMediaCollection('documents');

        expect($fromStream->mime_type)->toBe('image/jpeg')
            ->and($fromString->original_name)->toBe('text.txt');
    });

    it('queues attachments on an unsaved model and flushes them on save', function (): void {
        $owner = phase3Owner(persist: false);

        $result = $owner->addMedia(UploadedFile::fake()->image('pending.jpg', 20, 20))->toMediaCollection('avatars');

        expect($result->exists)->toBeFalse()
            ->and(Media::query()->where('model_id', $owner->getKey())->count())->toBe(0);

        $owner->save();

        expect($owner->getMedia('avatars'))->toHaveCount(1);
    });

    it('keeps flushing the remaining pending attachments when one is rejected', function (): void {
        $owner = phase3Owner(persist: false);

        $owner->addMedia(UploadedFile::fake()->create('payload.php', 1, 'application/x-php'))->toMediaCollection('documents');
        $owner->addMedia(UploadedFile::fake()->image('accepted.jpg', 20, 20))->toMediaCollection('avatars');

        expect(fn (): mixed => $owner->save())->toThrow(InvalidArgumentException::class)
            ->and($owner->getMedia('avatars'))->toHaveCount(1);
    });

    it('answers first and last media with a single limited query', function (): void {
        $owner = phase3Owner();
        MediaFactory::new()->forModel($owner, 'avatars')->createOne(['order_column' => 1]);
        MediaFactory::new()->forModel($owner, 'avatars')->createOne(['order_column' => 2]);

        DB::enableQueryLog();
        $first = $owner->getFirstMedia('avatars');
        $last = $owner->getLastMedia('avatars');
        $queries = collect(DB::getQueryLog())->pluck('query');
        DB::disableQueryLog();

        throw_unless($first instanceof Media && $last instanceof Media, RuntimeException::class, 'First and last media must be the Media model.');

        expect($first->order_column)->toBe(1)
            ->and($last->order_column)->toBe(2)
            ->and($queries)->toHaveCount(2)
            ->and($queries->every(fn (string $query): bool => str_contains(strtolower($query), 'limit')))->toBeTrue();
    });

    it('keeps the replaced file when the enclosing transaction rolls back', function (): void {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaCollections(): void
            {
                $this->addMediaCollection('avatar')->visibility('public')->singleFile();
            }
        });

        $owner->setAttribute('id', (string) Str::ulid());
        $owner->setAttribute('name', 'Rollback');
        $owner->setAttribute('email', 'rollback-'.uniqid().'@example.com');
        $owner->setAttribute('password', bcrypt('password'));
        $owner->exists = true;
        DB::table('users')->insert([
            'id'         => $owner->getKey(),
            'name'       => 'Rollback',
            'email'      => $owner->getAttribute('email'),
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $first = $owner->addMedia(UploadedFile::fake()->image('first.jpg', 20, 20))->toMediaCollection('avatar');
        $firstPath = $first->getPath() ?? '';
        $firstFileName = $first->file_name;

        try {
            DB::transaction(function () use ($owner): void {
                $owner->addMedia(UploadedFile::fake()->image('second.jpg', 20, 20))->toMediaCollection('avatar');

                throw new RuntimeException('rollback');
            });
        } catch (RuntimeException) {
            // The rollback is the point of the test.
        }

        expect(Media::query()->where('collection_name', 'avatar')->sole()->file_name)->toBe($firstFileName);
        Storage::disk($first->disk)->assertExists($firstPath);
    });

    it('copies conversions for pending attachments completed on save', function (): void {
        $owner = phase3Owner();
        $source = $owner->addMedia(UploadedFile::fake()->image('source.jpg', 40, 40))->toMediaCollection('remote');

        expect($source->hasGeneratedConversion('thumb'))->toBeTrue();

        // The avatars collection has no conversions, so a thumb on the copy can
        // only come from copying the source derivatives.
        $pendingOwner = phase3Owner(persist: false);
        $pendingOwner->addMedia(UploadedFile::fake()->image('copy.jpg', 40, 40))->copyingConversionsFrom($source)->toMediaCollection('avatars');
        $pendingOwner->save();

        $copied = $pendingOwner->getFirstMedia('avatars');

        expect($copied?->hasGeneratedConversion('thumb'))->toBeTrue();
    });

    it('honours collection disk and conversions disk', function (): void {
        $owner = phase3Owner();

        $media = $owner->addMedia(UploadedFile::fake()->image('remote.jpg', 100, 100))->toMediaCollection('remote');

        expect($media->disk)->toBe('s3')
            ->and($media->conversions_disk)->toBe('s3')
            ->and($media->hasGeneratedConversion('thumb'))->toBeTrue();
        Storage::disk('s3')->assertExists($media->conversionPath('thumb') ?? '');
    });

    it('resolves per-conversion fallbacks when the collection is empty', function (): void {
        $owner = phase3Owner();

        expect($owner->getFirstMediaUrl('gallery'))->toBe('https://cdn.example.test/base.webp')
            ->and($owner->getFirstMediaUrl('gallery', 'thumb'))->toBe('https://cdn.example.test/thumb.webp')
            ->and($owner->getFirstMediaPath('gallery', 'thumb'))->toBe('/fallbacks/thumb.webp')
            ->and($owner->getLastMediaUrl('gallery'))->toBe('https://cdn.example.test/base.webp');
    });

    it('supports wildcard retrieval, last media, and loadMedia', function (): void {
        $owner = phase3Owner();
        $owner->addMedia(UploadedFile::fake()->image('one.jpg', 20, 20))->toMediaCollection('avatars');
        $second = $owner->addMedia(UploadedFile::fake()->image('two.jpg', 20, 20))->toMediaCollection('gallery');

        $lastMedia = $owner->getLastMedia('gallery');
        throw_unless($lastMedia instanceof Media, RuntimeException::class, 'Last media must be the Media model.');

        expect($owner->getMedia('*'))->toHaveCount(2)
            ->and($owner->hasMedia('*'))->toBeTrue()
            ->and($lastMedia->id)->toBe($second->id)
            ->and($owner->getLastMediaUrl('gallery'))->toBe($second->getUrl());

        $owner->loadMedia('gallery');
        expect($owner->relationLoaded('media'))->toBeTrue()
            ->and($owner->getRelation('media'))->toHaveCount(1);
    });

    it('enforces the per-type size limit for programmatic uploads', function (): void {
        config(['media.limits.max_file_size_by_type' => ['image' => 1]]);
        $owner = phase3Owner();

        expect(fn (): mixed => $owner->addMedia(UploadedFile::fake()->image('big.jpg', 800, 800))->toMediaCollection('avatars'))
            ->toThrow(InvalidArgumentException::class);
    });

    it('rejects private collections configured to store conversions on the public disk', function (): void {
        $owner = phase3Owner();

        expect(fn (): mixed => $owner->addMedia(UploadedFile::fake()->createWithContent('notes.txt', 'hello world'))->toMediaCollection('private-misaligned'))
            ->toThrow(RuntimeException::class)
            ->and(Media::query()->count())->toBe(0)
            ->and(Storage::disk('local')->allFiles())->toBeEmpty();
    });

    it('keeps media on soft delete, removes it on force delete, and honours deletePreservingMedia', function (): void {
        $owner = phase3SoftOwner();
        $media = $owner->addMedia(UploadedFile::fake()->image('keep.jpg', 20, 20))->toMediaCollection('default');
        $path = $media->getPath() ?? '';

        $owner->delete();

        expect(Media::query()->whereKey($media->id)->exists())->toBeTrue();
        Storage::disk($media->disk)->assertExists($path);

        $owner->forceDelete();

        expect(Media::query()->whereKey($media->id)->exists())->toBeFalse()
            ->and(Storage::disk($media->disk)->exists($path))->toBeFalse();

        $preserver = phase3SoftOwner();
        $preserved = $preserver->addMedia(UploadedFile::fake()->image('stay.jpg', 20, 20))->toMediaCollection('default');
        $preservedPath = $preserved->getPath() ?? '';

        expect($preserver->deletePreservingMedia())->toBeTrue()
            ->and(Media::query()->whereKey($preserved->id)->exists())->toBeTrue();
        Storage::disk($preserved->disk)->assertExists($preservedPath);
    });
});

describe('InteractsWithMedia parity helpers', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
    });

    it('resolves the first media path with and without conversion', function (): void {
        $user = loginAsUser();

        expect($user->getFirstMediaPath('avatars'))->toBeNull();

        $media = $user->addMedia(UploadedFile::fake()->image('photo.jpg', 50, 50))->toMediaCollection('avatars');

        expect($user->getFirstMediaPath('avatars'))->toBe($media->getPath());
    });

    it('attaches every uploaded file key via addAllMediaFromRequest', function (): void {
        $user = loginAsUser();

        app()->instance(
            'request',
            Request::create('/media', 'POST', [], [], [
                'one' => UploadedFile::fake()->image('one.jpg', 20, 20),
                'two' => UploadedFile::fake()->image('two.jpg', 20, 20),
            ]),
        );

        $pending = $user->addAllMediaFromRequest();

        expect($pending)->toHaveCount(2);

        foreach ($pending as $item) {
            $item->toMediaCollection('default');
        }

        expect($user->getMedia('default'))->toHaveCount(2);
    });

    it('exposes registered collections under the Spatie name', function (): void {
        $user = loginAsUser();

        expect($user->getRegisteredMediaCollections())->toHaveKey('avatars');
    });

    it('filters media by custom properties or callback', function (): void {
        $user = loginAsUser();

        $tagged = $user->addMedia(UploadedFile::fake()->image('tagged.jpg', 20, 20))
            ->withCustomProperties(['tag' => 'hero'])
            ->toMediaCollection('gallery');
        $other = $user->addMedia(UploadedFile::fake()->image('other.jpg', 20, 20))
            ->withCustomProperties(['tag' => 'thumb'])
            ->toMediaCollection('gallery');

        expect($user->getMedia('gallery', ['tag' => 'hero'])->pluck('id')->all())->toBe([$tagged->id])
            ->and($user->getMedia('gallery', fn ($media): bool => $media->id === $other->id)->pluck('id')->all())->toBe([$other->id])
            ->and($user->hasMedia('gallery', ['tag' => 'hero']))->toBeTrue()
            ->and($user->hasMedia('gallery', ['tag' => 'missing']))->toBeFalse()
            ->and($user->getFirstMedia('gallery', ['tag' => 'thumb'])?->id)->toBe($other->id);
    });

    it('filters nested and non-string custom properties exactly', function (): void {
        $user = loginAsUser();

        $nested = $user->addMedia(UploadedFile::fake()->image('nested.jpg', 20, 20))
            ->withCustomProperties(['meta' => ['alt' => 'hero'], 'count' => 2])
            ->toMediaCollection('gallery');
        $flat = $user->addMedia(UploadedFile::fake()->image('flat.jpg', 20, 20))
            ->withCustomProperties(['a.b' => 'flat'])
            ->toMediaCollection('gallery');

        expect($user->getMedia('gallery', ['meta.alt' => 'hero'])->pluck('id')->all())->toBe([$nested->id])
            ->and($user->getMedia('gallery', ['a.b' => 'flat'])->pluck('id')->all())->toBe([$flat->id])
            ->and($user->getMedia('gallery', ['count' => 2])->pluck('id')->all())->toBe([$nested->id])
            ->and($user->getMedia('gallery', ['count' => '2'])->pluck('id')->all())->toBeEmpty();
    });
});
