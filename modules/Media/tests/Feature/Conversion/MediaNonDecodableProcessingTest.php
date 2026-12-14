<?php

declare(strict_types=1);

use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Attributes\WithoutIncrementing;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Modules\Media\Concerns\InteractsWithMedia;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Conversions\ConversionGenerator;
use Modules\Media\Database\Factories\MediaFactory;
use Modules\Media\Events\MediaProcessingFailed;
use Modules\Media\Jobs\GenerateConversionJob;
use Modules\Media\Models\Media;

describe('formats with no decodable still image', function (): void {
    beforeEach(function (): void {
        Storage::fake('public');
        Storage::fake('local');
        Event::fake([MessageLogged::class, MediaProcessingFailed::class]);
        // The skip contract below is GD-specific: GD cannot decode these
        // formats, so no conversion is attempted.
        config(['images.default' => 'gd']);
    });

    /**
     * An owner whose gallery collection has a conversion, so the job really
     * resolves a configured conversion for each probed media item.
     */
    function convertingOwner(): Model&HasMedia
    {
        $owner = registerMorphAlias(new #[Table(name: 'users', key: 'id', keyType: 'string')] #[WithoutIncrementing] class extends Model implements HasMedia
        {
            use InteractsWithMedia;

            public function registerMediaConversions(?Media $media = null): void
            {
                $this->addMediaConversion('thumb')->width(320);
            }
        });

        $ownerId = (string) Str::ulid();
        DB::table('users')->insert([
            'id' => $ownerId,
            'name' => 'Converting owner',
            'email' => 'converting-'.uniqid().'@example.com',
            'password' => bcrypt('password'),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $owner->setAttribute('id', $ownerId);
        $owner->exists = true;

        return $owner;
    }

    /**
     * HEIC/HEIF bytes are irrelevant to the job once the mime is set; AVIF
     * needs a real image where GD supports it so the legitimate conversion
     * can succeed. Nothing is read from the developer's local corpus.
     */
    function fixtureBytes(string $kind): string
    {
        if ($kind !== 'avif' || ! function_exists('imageavif')) {
            return $kind.' fixture';
        }

        $image = imagecreatetruecolor(32, 32);
        ob_start();
        imageavif($image);
        $bytes = ob_get_clean();
        imagedestroy($image);

        return is_string($bytes) ? $bytes : 'avif fixture';
    }

    it('stays processed without a conversion error', function (string $mime, string $extension, string $kind, int $expectedConversions): void {
        $owner = convertingOwner();
        $media = MediaFactory::new()->forModel($owner, 'gallery')->createOne([
            'mime_type' => $mime,
            'file_name' => 'probe.'.$extension,
            'processing_status' => 'pending',
        ]);
        Storage::disk($media->disk)->put($media->getPath() ?? '', fixtureBytes($kind));

        new GenerateConversionJob((string) $media->id, 'thumb')->handle(resolve(ConversionGenerator::class));

        $processed = $media->fresh();
        throw_unless($processed instanceof Media, RuntimeException::class, 'Processed media was not found.');

        expect($processed->processing_status->value)->toBe('processed')
            ->and($processed->processing_error)->toBeNull()
            ->and(collect(is_array($processed->generated_conversions) ? $processed->generated_conversions : [])->filter(fn ($g): bool => (bool) $g)->count())->toBe($expectedConversions);

        Event::assertNotDispatched(MediaProcessingFailed::class);
    })->with([
        'heic' => ['image/heic', 'heic', 'heic', 0],
        'heif' => ['image/heif', 'heif', 'heif', 0],
        'avif' => ['image/avif', 'avif', 'avif', function_exists('imageavif') ? 1 : 0],
    ]);

    it('records a failed conversion when Imagick cannot decode the bytes', function (): void {
        config(['images.default' => 'imagick']);
        $owner = convertingOwner();
        $media = MediaFactory::new()->forModel($owner, 'gallery')->createOne([
            'mime_type' => 'image/heic',
            'file_name' => 'probe.heic',
            'processing_status' => 'pending',
        ]);
        Storage::disk($media->disk)->put($media->getPath() ?? '', 'heic fixture');

        new GenerateConversionJob((string) $media->id, 'thumb')->handle(resolve(ConversionGenerator::class));

        $processed = $media->fresh();
        throw_unless($processed instanceof Media, RuntimeException::class, 'Processed media was not found.');

        expect($processed->processing_status->value)->toBe('failed')
            ->and($processed->processing_error)->toBe('Conversion failed: thumb');
    })->skip(! extension_loaded('imagick'), 'Imagick extension is not available.');
});
