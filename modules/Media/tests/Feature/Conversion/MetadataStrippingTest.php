<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Media\Concerns\InteractsWithMedia;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Models\Media;

describe('metadata stripping', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        config([
            'media.queue.conversions_by_default' => false,
            'media.responsive.widths' => [32],
            'media.placeholder.enabled' => true,
        ]);
    });

    function metadataStripOwner(): Model&HasMedia
    {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaCollections(): void
            {
                $this->addMediaCollection('gallery')->withResponsiveImages();
            }

            public function registerMediaConversions(?Media $media = null): void
            {
                $this->addMediaConversion('thumbnail')
                    ->width(32)
                    ->format('webp')
                    ->performOnCollections('gallery');
            }
        });

        $ownerId = (string) Str::ulid();
        $owner->setAttribute('id', $ownerId);
        $owner->exists = true;

        DB::table('users')->insert([
            'id' => $ownerId,
            'name' => 'Metadata',
            'email' => 'metadata-'.uniqid().'@example.com',
            'password' => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $owner;
    }

    function jpegWithExifPayload(): string
    {
        $jpeg = (string) UploadedFile::fake()->image('shot.jpg', 100, 80)->getContent();
        $exifPayload = "Exif\x00\x00FAKEGPSDATA";
        $exifSegment = "\xFF\xE1".pack('n', strlen($exifPayload) + 2).$exifPayload;

        return substr_replace($jpeg, $exifSegment, 2, 0);
    }

    it('strips metadata from the stored original', function (string $driver): void {
        if ($driver === 'imagick' && ! extension_loaded('imagick')) {
            $this->markTestSkipped('Imagick is not installed.');
        }

        config(['images.default' => $driver]);
        $owner = metadataStripOwner();

        $media = $owner->addMedia(UploadedFile::fake()->createWithContent('shot.jpg', jpegWithExifPayload()))
            ->toMediaCollection('gallery');

        $bytes = (string) Storage::disk($media->disk)->get($media->getPath() ?? '');

        expect($bytes)->not->toContain('Exif')->not->toContain('FAKEGPSDATA');
    })->with(['gd', 'imagick']);

    it('strips metadata from generated derivatives', function (string $driver): void {
        if ($driver === 'imagick' && ! extension_loaded('imagick')) {
            $this->markTestSkipped('Imagick is not installed.');
        }

        config(['images.default' => $driver]);
        $owner = metadataStripOwner();

        // Keep the source bytes so every derivative is generated from an
        // EXIF-bearing original instead of an already-sanitized one.
        $media = $owner->addMedia(UploadedFile::fake()->createWithContent('shot.jpg', jpegWithExifPayload()))
            ->preservingOriginal()
            ->toMediaCollection('gallery');

        $conversionDisk = $media->conversions_disk ?? $media->disk;
        $conversionPath = $media->conversionPath('thumbnail');
        $conversionBytes = is_string($conversionPath)
            ? (string) Storage::disk($conversionDisk)->get($conversionPath)
            : '';

        $entries = is_array($media->responsive_images['original'] ?? null) ? $media->responsive_images['original'] : [];
        $firstEntry = $entries === [] ? null : reset($entries);
        $responsivePath = is_array($firstEntry) ? $firstEntry['path'] : null;
        $responsiveBytes = is_string($responsivePath)
            ? (string) Storage::disk($conversionDisk)->get($responsivePath)
            : '';

        $placeholder = $media->getPlaceholder();
        $placeholderBytes = is_string($placeholder) && str_contains($placeholder, ',')
            ? (string) base64_decode(explode(',', $placeholder, 2)[1], true)
            : '';

        expect($conversionBytes)->not->toContain('Exif')->not->toContain('FAKEGPSDATA')
            ->and($responsiveBytes)->not->toContain('Exif')->not->toContain('FAKEGPSDATA')
            ->and($placeholderBytes)->not->toContain('Exif')->not->toContain('FAKEGPSDATA');
    })->with(['gd', 'imagick']);
});
