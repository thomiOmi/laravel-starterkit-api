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
use Modules\Media\Services\MediaPresentationService;

// The gd dataset is a smoke test only: GD drops metadata while encoding, so it
// passes even without the strip config. Real regression coverage comes from the
// imagick dataset, which is skipped when the extension is missing.
describe('metadata stripping', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        config([
            'media.queue.conversions_by_default' => false,
            'media.responsive.widths'            => [32],
            'media.placeholder.enabled'          => true,
        ]);
    });

    $jpegWithExifPayload = function (): string {
        $jpeg = (string) UploadedFile::fake()->image('shot.jpg', 100, 80)->getContent();
        $exifPayload = "Exif\x00\x00FAKEGPSDATA";
        $exifSegment = "\xFF\xE1".pack('n', strlen($exifPayload) + 2).$exifPayload;

        return substr_replace($jpeg, $exifSegment, 2, 0);
    };

    $jpegWithIccProfilePayload = function () use ($jpegWithExifPayload): string {
        // Minimal but structurally valid ICC header (132 bytes, zero tags):
        // ImageMagick rejects an arbitrary blob when re-applying the profile.
        $header = str_repeat("\0", 128);
        $header = substr_replace($header, pack('N', 132), 0, 4); // profile size
        $header = substr_replace($header, 'mntr', 12, 4);        // device class
        $header = substr_replace($header, 'RGB ', 16, 4);        // color space
        $header = substr_replace($header, 'XYZ ', 20, 4);        // PCS
        $header = substr_replace($header, 'acsp', 36, 4);        // signature
        $header = substr_replace($header, 'APPL', 40, 4);        // platform
        $header = substr_replace($header, 'MEDIAICC', 84, 8);
        // unique marker
        $iccProfile = $header.pack('N', 0);                      // tag count

        $imagick = new Imagick;
        $imagick->readImageBlob($jpegWithExifPayload());
        $imagick->setImageProfile('icc', $iccProfile);
        $imagick->setImageFormat('jpeg');

        return $imagick->getImagesBlob();
    };

    $metadataStripOwner = function (): Model&HasMedia {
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
            'id'         => $ownerId,
            'name'       => 'Metadata',
            'email'      => 'metadata-'.uniqid().'@example.com',
            'password'   => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return $owner;
    };

    it('strips metadata from the stored original', function (string $driver) use ($jpegWithExifPayload, $metadataStripOwner): void {
        if ($driver === 'imagick' && ! extension_loaded('imagick')) {
            $this->markTestSkipped('Imagick is not installed.');
        }

        config(['images.default' => $driver]);
        $owner = $metadataStripOwner();

        $media = $owner->addMedia(UploadedFile::fake()->createWithContent('shot.jpg', $jpegWithExifPayload()))
            ->toMediaCollection('gallery');

        $bytes = (string) Storage::disk($media->disk)->get($media->getPath() ?? '');

        expect($bytes)->not->toContain('Exif')->not->toContain('FAKEGPSDATA');
    })->with(['gd', 'imagick']);

    it('strips metadata from generated derivatives', function (string $driver) use ($jpegWithExifPayload, $metadataStripOwner): void {
        if ($driver === 'imagick' && ! extension_loaded('imagick')) {
            $this->markTestSkipped('Imagick is not installed.');
        }

        config(['images.default' => $driver]);
        $owner = $metadataStripOwner();

        // Keep the source bytes so every derivative is generated from an
        // EXIF-bearing original instead of an already-sanitized one.
        $media = $owner->addMedia(UploadedFile::fake()->createWithContent('shot.jpg', $jpegWithExifPayload()))
            ->preservingOriginal()
            ->toMediaCollection('gallery');

        $media->refresh();

        $conversionDisk = $media->conversions_disk ?? $media->disk;
        $conversionPath = $media->conversionPath('thumbnail');
        expect($conversionPath)->toBeString();
        $conversionBytes = (string) Storage::disk($conversionDisk)->get((string) $conversionPath);
        expect($conversionBytes)->not->toBeEmpty();

        $entries = is_array($media->responsive_images['original'] ?? null) ? $media->responsive_images['original'] : [];
        $firstEntry = $entries === [] ? null : reset($entries);
        $responsivePath = is_array($firstEntry) ? $firstEntry['path'] : null;
        expect($responsivePath)->toBeString();
        $responsiveBytes = (string) Storage::disk($conversionDisk)->get((string) $responsivePath);
        expect($responsiveBytes)->not->toBeEmpty();

        $placeholder = resolve(MediaPresentationService::class)->placeholder($media);
        expect($placeholder)->toBeString()->toContain(',');
        $placeholderBytes = (string) base64_decode(explode(',', (string) $placeholder, 2)[1], true);
        expect($placeholderBytes)->not->toBeEmpty()
            ->and($conversionBytes)->not->toContain('Exif')->not->toContain('FAKEGPSDATA')
            ->and($responsiveBytes)->not->toContain('Exif')->not->toContain('FAKEGPSDATA')
            ->and($placeholderBytes)->not->toContain('Exif')->not->toContain('FAKEGPSDATA');
    })->with(['gd', 'imagick']);

    it('keeps the ICC profile while stripping EXIF', function () use ($jpegWithIccProfilePayload, $metadataStripOwner): void {
        if (! extension_loaded('imagick')) {
            $this->markTestSkipped('Imagick is not installed.');
        }

        config(['images.default' => 'imagick']);
        $owner = $metadataStripOwner();
        $payload = $jpegWithIccProfilePayload();

        $media = $owner->addMedia(UploadedFile::fake()->createWithContent('shot.jpg', $payload))
            ->toMediaCollection('gallery');

        $bytes = (string) Storage::disk($media->disk)->get($media->getPath() ?? '');

        expect($bytes)->not->toBe($payload)
            ->and($bytes)->toContain('MEDIAICC')
            ->and($bytes)->not->toContain('FAKEGPSDATA');
    });
});
