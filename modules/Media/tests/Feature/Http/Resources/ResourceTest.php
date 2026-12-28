<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Media\Concerns\InteractsWithMedia;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Database\Factories\MediaFactory;
use Modules\Media\Http\Resources\MediaResource;
use Modules\Media\Models\Media;
use Modules\Media\Support\Conversions\Conversion;
use Modules\Media\Support\MediaManager;

covers(MediaResource::class);

describe('MediaResource conversion and fallback mapping', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
    });

    /**
     * Persist an owner row whose 'gallery' collection declares both a
     * fallback url and a fallback path, then return a model instance that
     * can be used as the media owner.
     */
    function fallbackOwner(): Model&HasMedia
    {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaCollections(): void
            {
                $this->addMediaCollection('gallery')
                    ->useFallbackUrl('https://cdn.example.test/gallery.webp')
                    ->useFallbackPath('fallbacks/gallery.webp');
            }
        });

        $ownerId = (string) Str::ulid();
        $owner->setAttribute('id', $ownerId);
        $owner->exists = true;

        DB::table('users')->insert([
            'id'         => $ownerId,
            'name'       => 'Fallback',
            'email'      => 'fallback-'.uniqid().'@example.com',
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $owner;
    }

    it('maps every conversion to its url keyed by conversion name', function (): void {
        $media = MediaFactory::new()->public()->createOne([
            'generated_conversions' => ['thumbnail' => true, 'medium' => true],
        ]);

        foreach (['thumbnail', 'medium'] as $name) {
            $fileName = resolve(MediaManager::class)->fileNamer()->conversionFileName($media->file_name, new Conversion($name));
            Storage::disk($media->conversions_disk ?? $media->disk)
                ->put($media->getConversionsDirectory().'/'.basename($fileName), 'content');
        }

        $data = new MediaResource($media)->resolve(new Request);

        $conversions = $data['conversions'];
        throw_unless(is_array($conversions), RuntimeException::class, 'Conversions was not an array.');

        expect($conversions)->toHaveKeys(['thumbnail', 'medium'])
            ->and($conversions['thumbnail'])->toBeString()
            ->and($conversions['medium'])->toBeString();
    });

    it('resolves conversion urls from the generated flag without storage probing', function (): void {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaConversions(?Media $media = null): void
            {
                $this->addMediaConversion('thumbnail');
            }
        });
        $ownerId = (string) Str::ulid();
        $owner->setAttribute('id', $ownerId);
        $owner->exists = true;
        DB::table('users')->insert([
            'id'         => $ownerId,
            'name'       => 'Owner',
            'email'      => 'owner-'.uniqid().'@example.com',
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $media = MediaFactory::new()->public()->forModel($owner, 'gallery')->createOne([
            'generated_conversions' => ['thumbnail' => true],
        ]);
        $fileName = resolve(MediaManager::class)->fileNamer()->conversionFileName($media->file_name, new Conversion('thumbnail'));
        Storage::disk($media->conversions_disk ?? $media->disk)
            ->put($media->getConversionsDirectory().'/'.basename($fileName), 'content');

        $disk = Storage::disk($media->conversions_disk ?? $media->disk);
        $spyDisk = Mockery::mock($disk)->makePartial();
        $spyDisk->shouldNotReceive('exists');
        $spyDisk->shouldNotReceive('files');
        Storage::set($media->conversions_disk ?? $media->disk, $spyDisk);

        $data = new MediaResource($media)->resolve(new Request);

        $conversions = $data['conversions'];
        throw_unless(is_array($conversions), RuntimeException::class, 'Conversions was not an array.');

        expect($conversions['thumbnail'])->toBeString();
    });

    it('maps conversions of private media to null because no url exists', function (): void {
        $media = MediaFactory::new()->createOne([
            'generated_conversions' => ['thumbnail' => true],
        ]);

        $data = new MediaResource($media)->resolve(new Request);

        $conversions = $data['conversions'];
        throw_unless(is_array($conversions), RuntimeException::class, 'Conversions was not an array.');

        expect($conversions)->toHaveKey('thumbnail')
            ->and($conversions['thumbnail'])->toBeNull();
    });

    it('leaves conversions empty when none are registered', function (): void {
        $media = MediaFactory::new()->public()->createOne();

        $data = new MediaResource($media)->resolve(new Request);

        expect($data['conversions'])->toBe([]);
    });

    it('exposes the fallback url declared by the owning collection', function (): void {
        $owner = fallbackOwner();

        $media = MediaFactory::new()->forModel($owner, 'gallery')->createOne();
        $media->load('model');

        $data = new MediaResource($media)->resolve(new Request);

        expect($data['fallback_url'])->toBe('https://cdn.example.test/gallery.webp')
            ->and($data)->not->toHaveKey('fallback_path');
    });

    it('falls back to the collection url when private media has no url of its own', function (): void {
        $owner = fallbackOwner();

        $media = MediaFactory::new()->forModel($owner, 'gallery')->createOne();
        $media->load('model');

        $data = new MediaResource($media)->resolve(new Request);

        expect($data['url'])->toBe('https://cdn.example.test/gallery.webp');
    });

    it('leaves fallback fields null for a media whose collection declares none', function (): void {
        $owner = fallbackOwner();

        $media = MediaFactory::new()->forModel($owner, 'default')->createOne();
        $media->load('model');

        $data = new MediaResource($media)->resolve(new Request);

        expect($data['fallback_url'])->toBeNull()
            ->and($data)->not->toHaveKey('fallback_path');
    });

    it('prefers the pre-resolved url over the collection fallback', function (): void {
        $owner = fallbackOwner();

        $media = MediaFactory::new()->forModel($owner, 'gallery')->createOne();
        $media->load('model');

        $data = new MediaResource($media)->withResolvedUrl('https://signed.example.test/media')->resolve(new Request);

        expect($data['url'])->toBe('https://signed.example.test/media');
    });

    it('does not let collection keys replace the url in resource collections', function (): void {
        $owner = fallbackOwner();

        $media = MediaFactory::new()->forModel($owner, 'gallery')->createOne();

        $data = MediaResource::collection([$media])->resolve(new Request);
        throw_unless(is_array($data[0] ?? null), RuntimeException::class, 'Resource collection did not resolve to an array.');

        expect($data[0]['url'])->toBe('https://cdn.example.test/gallery.webp');
    });

    it('ignores a model_type that is not an eloquent model', function (): void {
        $media = MediaFactory::new()->createOne([
            'model_type' => Str::class,
            'model_id'   => '1',
        ]);

        $data = new MediaResource($media)->resolve(new Request);

        expect($data['fallback_url'])->toBeNull()
            ->and($data)->not->toHaveKey('fallback_path')
            ->and($data['url'])->toBeNull();
    });

    it('does not expose processing state', function (): void {
        $media = MediaFactory::new()->createOne();

        $data = new MediaResource($media)->resolve(new Request);

        expect($data)->not->toHaveKey('processing_status')
            ->and($data)->not->toHaveKey('processing_error')
            ->and($data)->not->toHaveKey('processed_at');
    });

    it('exposes a type derived from the mime type for images and documents', function (string $mime, string $expected): void {
        $media = MediaFactory::new()->createOne([
            'file_name' => 'document.pdf',
            'mime_type' => $mime,
        ]);

        $data = new MediaResource($media)->resolve(new Request);

        expect($data['type'])->toBe($expected)
            ->and($data['mime_type'])->toBe($mime)
            ->and($data['id'])->toBe($media->id)
            ->and($data['file_name'])->toBe('document.pdf')
            ->and($data)->toHaveKeys(['name', 'size', 'visibility', 'url', 'created_at']);
    })->with([
        'image'    => ['image/png', 'image'],
        'document' => ['application/pdf', 'document'],
    ]);
});
