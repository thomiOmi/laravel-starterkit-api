<?php

declare(strict_types=1);

namespace Modules\Media\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Image\ImageException;
use Illuminate\Support\Facades\Image;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Events\MediaHasBeenAdded;
use Modules\Media\Events\MediaProcessingFailed;
use Modules\Media\Exceptions\MediaConversionDefinitionRejected;
use Modules\Media\Exceptions\MediaUploadRejected;
use Modules\Media\Models\Media;
use Modules\Media\Payloads\V1\MediaUploadPayload;
use Modules\Media\Services\ConversionService;
use Modules\Media\Services\DiskResolverService;
use Modules\Media\Services\MediaRecordService;
use Modules\Media\Services\UploadGuardService;
use Modules\Media\Support\Conversions\Manipulations;
use Modules\Media\Support\Detection\AnimatedImage;
use Modules\Media\Support\Detection\ImageDimensions;
use Modules\Media\Support\Detection\MediaMimeType;
use Modules\Media\Support\MediaManager;
use Modules\Media\Support\StorageOptions;
use RuntimeException;
use Throwable;

/**
 * Store an uploaded file on the configured disk and persist a Media row.
 *
 * Decodable still images are re-encoded in their original format with
 * EXIF orientation applied, which drops embedded metadata (including GPS)
 * from the stored bytes. Uploads carrying manipulations for the original
 * itself additionally go through the optimizing pipeline. Animated or
 * undecodable images, explicit preservingOriginal() uploads, and
 * non-images are stored as-is; conversions process their own derivatives.
 *
 * Guards, disk choices, and row persistence live in dedicated services so
 * this action only orchestrates the upload flow.
 */
final readonly class UploadMediaAction
{
    public function __construct(
        private UploadGuardService $uploadGuard,
        private DiskResolverService $diskResolver,
        private MediaRecordService $mediaRecord,
    ) {}

    /**
     * @throws Throwable When the media row cannot be persisted; the stored
     *                   file is removed again so no orphan is left behind.
     *
     * @return array{media: Media, url: string|null}
     */
    public function handle(MediaUploadPayload $payload, Model $model, ?Model $uploader = null): array
    {
        $this->uploadGuard->guardFileName($payload->file->getClientOriginalName());
        $this->uploadGuard->guardAllowedExtension($payload->file->getClientOriginalName());

        $detectedMime = $this->uploadGuard->guardDetectedMime($payload->file);
        $this->uploadGuard->guardSize($payload->file, $detectedMime);
        $this->uploadGuard->guardImageDimensions($payload->file);
        $this->uploadGuard->scanForMalware($payload->file);
        $this->uploadGuard->guardCollectionAcceptance($payload, $model, $detectedMime);

        // Still images are re-encoded (orientation applied, metadata such
        // as EXIF GPS dropped) so stored originals never leak embedded
        // metadata. Explicit preservingOriginal() uploads, animated
        // images, and non-images keep their bytes untouched.
        if ($payload->preservingOriginal) {
            return $this->dispatchUploaded($this->storeRaw($payload, $model, $uploader), $payload);
        }

        if ($payload->manipulations !== []) {
            try {
                return $this->dispatchUploaded($this->storeProcessedImage($payload, $model, $uploader), $payload);
            } catch (ImageException) {
                // Undecodable bytes that still passed extension validation are
                // stored untouched rather than failing the whole upload.
                return $this->dispatchUploaded($this->storeRaw($payload, $model, $uploader), $payload);
            }
        }

        if ($this->isStrippableStillImage($payload->file, $detectedMime)) {
            try {
                return $this->dispatchUploaded($this->storeProcessedImage($payload, $model, $uploader, sanitizeOnly: true), $payload);
            } catch (ImageException) {
                return $this->dispatchUploaded($this->storeRaw($payload, $model, $uploader), $payload);
            }
        }

        return $this->dispatchUploaded($this->storeRaw($payload, $model, $uploader), $payload);
    }

    /**
     * Announce a finished upload to listeners.
     *
     * @param array{media: Media, url: string|null} $result
     *
     * @return array{media: Media, url: string|null}
     */
    private function dispatchUploaded(array $result, MediaUploadPayload $payload): array
    {
        event(new MediaHasBeenAdded($result['media']));

        try {
            $this->dispatchConversions($result['media'], $payload->onQueue);
        } catch (MediaConversionDefinitionRejected $mediaConversionDefinitionRejected) {
            // The row and the file are already stored: a rejected custom
            // definition must not turn the upload into a 500 afterwards.
            // Other configuration failures still surface loudly.
            Log::error('Media conversion dispatch failed after upload.', [
                'media_id' => $result['media']->id,
                'error'    => $mediaConversionDefinitionRejected->getMessage(),
            ]);
            event(new MediaProcessingFailed($result['media'], $mediaConversionDefinitionRejected->getMessage()));
        }

        return $result;
    }

    private function dispatchConversions(Media $media, ?string $queue = null): void
    {
        resolve(ConversionService::class)->dispatch($media, $queue);
    }

    /**
     * @return array{media: Media, url: string|null}
     */
    private function storeProcessedImage(MediaUploadPayload $payload, Model $model, ?Model $uploader = null, bool $sanitizeOnly = false): array
    {
        $visibility = $this->diskResolver->resolveVisibility($payload->collectionName, $model);
        $disk = $this->diskResolver->resolveDisk($payload, $visibility, $model);
        $conversionsDisk = $this->diskResolver->resolveConversionsDisk($payload, $model, $disk);
        $this->diskResolver->guardDiskAlignment($visibility, $disk, $conversionsDisk);
        // Sanitize-only re-encodes in the original format (orientation
        // applied, embedded metadata dropped) without optimize(), which
        // would silently convert the upload to WebP.
        $image = Image::fromUpload($payload->file)->orient();

        if (! $sanitizeOnly) {
            $image = Manipulations::apply($image->optimize(), $payload->manipulations);
        }

        $storedPath = $image->store(dirname($this->diskResolver->originalUploadPath($model, $payload->collectionName, $payload->file->hashName())), $disk, StorageOptions::forVisibility($visibility->value, $payload->customHeaders));

        throw_if($storedPath === false, ImageException::class, 'The processed image could not be stored.');

        try {
            $fullPath = $this->applyFileNamer($storedPath, $disk);
        } catch (Throwable $throwable) {
            Storage::disk($disk)->delete($storedPath);

            throw $throwable;
        }

        /** @var array<string, mixed> $metadata */
        $metadata = array_filter([
            'width'  => $image->width(),
            'height' => $image->height(),
        ]);

        $media = $this->mediaRecord->persistRow(
            payload: $payload,
            model: $model,
            uploader: $uploader,
            disk: $disk,
            conversionsDisk: $conversionsDisk,
            fullPath: $fullPath,
            mimeType: $image->mimeType(),
            size: $this->storedSize($disk, $fullPath),
            metadata: $metadata,
        );

        return ['media' => $media, 'url' => $media->getUrl()];
    }

    /**
     * Whether the upload is a still image that can be safely re-encoded
     * to drop embedded metadata. GIF is excluded: it carries no EXIF
     * profile, and re-encoding rewrites the header and may disturb the
     * palette. Animated images keep their bytes so animation is
     * preserved; undecodable formats fall back to raw storage via the
     * ImageException catch in handle().
     */
    private function isStrippableStillImage(UploadedFile $file, string $detectedMime): bool
    {
        if (! in_array($detectedMime, ['image/jpeg', 'image/png', 'image/webp', 'image/bmp', 'image/avif', 'image/heic', 'image/heif'], true)) {
            return false;
        }

        $realPath = $file->getRealPath();

        return is_string($realPath) && $realPath !== '' && ! AnimatedImage::fromPath($realPath);
    }

    /**
     * @return array{media: Media, url: string|null}
     */
    private function storeRaw(MediaUploadPayload $payload, Model $model, ?Model $uploader = null): array
    {
        $visibility = $this->diskResolver->resolveVisibility($payload->collectionName, $model);
        $disk = $this->diskResolver->resolveDisk($payload, $visibility, $model);
        $conversionsDisk = $this->diskResolver->resolveConversionsDisk($payload, $model, $disk);
        $this->diskResolver->guardDiskAlignment($visibility, $disk, $conversionsDisk);
        $file = $payload->file;
        $filename = resolve(MediaManager::class)->fileNamer()->originalFileName($file->hashName());
        $fullPath = $this->diskResolver->originalUploadPath($model, $payload->collectionName, $filename);

        if (Storage::disk($disk)->exists($fullPath)) {
            throw new MediaUploadRejected(__('validation.media_name_collision'));
        }

        $stored = Storage::disk($disk)->putFileAs(dirname($fullPath), $file, basename($fullPath), StorageOptions::forVisibility($visibility->value, $payload->customHeaders));

        if ($stored === false) {
            throw new RuntimeException(__('validation.media_store_failed'));
        }

        $detectedMime = $this->uploadGuard->detectedMime($file);
        $realPath = $file->getRealPath();
        $dimensions = MediaMimeType::isImage($detectedMime) && is_string($realPath) && $realPath !== ''
            ? ImageDimensions::measure($realPath)
            : null;

        $media = $this->mediaRecord->persistRow(
            payload: $payload,
            model: $model,
            uploader: $uploader,
            disk: $disk,
            conversionsDisk: $conversionsDisk,
            fullPath: $fullPath,
            mimeType: $detectedMime,
            size: (int) $file->getSize(),
            metadata: $dimensions ?? [],
        );

        return ['media' => $media, 'url' => $media->getUrl()];
    }

    /**
     * Rename a just-stored file through the configured file namer.
     *
     * Explicit per-call names (FileAdder::usingFileName/sanitizer) already
     * rebuilt the UploadedFile before this action runs, so the namer only sees
     * the final candidate name. The default namer is identity: no move happens.
     */
    private function applyFileNamer(string $storedPath, string $disk): string
    {
        $candidate = resolve(MediaManager::class)->fileNamer()->originalFileName(basename($storedPath));

        if ($candidate === '' || $candidate === basename($storedPath)) {
            return $storedPath;
        }

        $target = dirname($storedPath).'/'.$candidate;

        if (Storage::disk($disk)->exists($target)) {
            throw new MediaUploadRejected(__('validation.media_name_collision'));
        }

        if (! Storage::disk($disk)->move($storedPath, $target)) {
            throw new RuntimeException(__('validation.media_store_failed'));
        }

        return $target;
    }

    /**
     * Read the size of a just-stored file, removing it again on failure.
     *
     * The size is read after the bytes were written but before the row is
     * persisted, so a storage failure here would otherwise leave an orphan
     * that is not referenced anywhere.
     */
    private function storedSize(string $disk, string $path): int
    {
        try {
            return (int) Storage::disk($disk)->size($path);
        } catch (Throwable $throwable) {
            try {
                Storage::disk($disk)->delete($path);
            } catch (Throwable) {
                // Keep the original failure: an orphaned file is recoverable
                // through media:cleanup, a masked exception is not.
            }

            throw $throwable;
        }
    }
}
