<?php

declare(strict_types=1);

namespace Modules\Media\Actions;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Image\ImageException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Image;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Enums\MediaVisibilityEnum;
use Modules\Media\Events\MediaHasBeenAdded;
use Modules\Media\Exceptions\MediaCollectionRejectsFile;
use Modules\Media\MediaCollections\File;
use Modules\Media\MediaCollections\MediaCollection;
use Modules\Media\Models\Media;
use Modules\Media\Payloads\V1\MediaUploadPayload;
use Modules\Media\Services\ConversionService;
use Modules\Media\Support\Conversions\Manipulations;
use Modules\Media\Support\Detection\AnimatedImage;
use Modules\Media\Support\Detection\FileHash;
use Modules\Media\Support\Detection\ImageDimensions;
use Modules\Media\Support\Detection\MediaMimeType;
use Modules\Media\Support\FileNamer\MediaFileNamer;
use Modules\Media\Support\Guards\DisallowedExtensions;
use Modules\Media\Support\Limits\FileSizeLimit;
use Modules\Media\Support\Scanners\MediaScanner;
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
 */
final readonly class UploadMediaAction
{
    /**
     * @return array{media: Media, url: string|null}
     *
     * @throws Throwable When the media row cannot be persisted; the stored
     *                   file is removed again so no orphan is left behind.
     */
    public function handle(MediaUploadPayload $payload, Model $model, ?Model $uploader = null): array
    {
        $this->guardFileName($payload->file->getClientOriginalName());
        $this->guardAllowedExtension($payload->file->getClientOriginalName());
        $detectedMime = $this->guardDetectedMime($payload->file);
        $this->guardSize($payload->file, $detectedMime);
        $this->guardImageDimensions($payload->file);
        $this->scanForMalware($payload->file);
        $this->guardCollectionAcceptance($payload, $model, $detectedMime);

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
     * @param  array{media: Media, url: string|null}  $result
     * @return array{media: Media, url: string|null}
     */
    private function dispatchUploaded(array $result, MediaUploadPayload $payload): array
    {
        event(new MediaHasBeenAdded($result['media']));

        $this->dispatchConversions($result['media'], $payload->onQueue);

        return $result;
    }

    private function dispatchConversions(Media $media, ?string $queue = null): void
    {
        resolve(ConversionService::class)->dispatch($media, $queue);
    }

    /**
     * Storage path for an original upload, resolved through the media
     * path generator (including per-model overrides) via an unsaved
     * Media carrier that is never persisted. The directory part of a
     * generator path must not depend on the file name, so callers may
     * pass a candidate name and take dirname() when only the
     * directory is needed before the final name is known.
     */
    private function originalUploadPath(Model $model, string $collectionName, string $fileName): string
    {
        $probe = new Media;
        $probe->forceFill([
            'model_type' => $model->getMorphClass(),
            'model_id' => $model->getKey(),
            'collection_name' => $collectionName,
            'file_name' => $fileName,
        ]);

        $path = $probe->getPath();

        throw_unless(is_string($path) && $path !== '', RuntimeException::class, __('validation.media_store_failed'));

        return $path;
    }

    /**
     * @return array{media: Media, url: string|null}
     */
    private function storeProcessedImage(MediaUploadPayload $payload, Model $model, ?Model $uploader = null, bool $sanitizeOnly = false): array
    {
        $visibility = $this->resolveVisibility($payload->collectionName, $model);
        $disk = $this->resolveDisk($payload, $visibility, $model);
        $conversionsDisk = $this->resolveConversionsDisk($payload, $model, $disk);
        $this->guardDiskAlignment($visibility, $disk, $conversionsDisk);
        // Sanitize-only re-encodes in the original format (orientation
        // applied, embedded metadata dropped) without optimize(), which
        // would silently convert the upload to WebP.
        $image = Image::fromUpload($payload->file)->orient();

        if (! $sanitizeOnly) {
            $image = Manipulations::apply($image->optimize(), $payload->manipulations);
        }

        $storedPath = $image->store(dirname($this->originalUploadPath($model, $payload->collectionName, $payload->file->hashName())), $disk, StorageOptions::forVisibility($visibility->value, $payload->customHeaders));

        throw_if($storedPath === false, ImageException::class, 'The processed image could not be stored.');

        try {
            $fullPath = $this->applyFileNamer($storedPath, $disk);
        } catch (Throwable $throwable) {
            Storage::disk($disk)->delete($storedPath);

            throw $throwable;
        }

        /** @var array<string, mixed> $metadata */
        $metadata = array_filter([
            'width' => $image->width(),
            'height' => $image->height(),
        ]);

        $media = $this->persistRow(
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
        $visibility = $this->resolveVisibility($payload->collectionName, $model);
        $disk = $this->resolveDisk($payload, $visibility, $model);
        $conversionsDisk = $this->resolveConversionsDisk($payload, $model, $disk);
        $this->guardDiskAlignment($visibility, $disk, $conversionsDisk);
        $file = $payload->file;
        $filename = resolve(MediaFileNamer::class)->originalFileName($file->hashName());
        $fullPath = $this->originalUploadPath($model, $payload->collectionName, $filename);

        if (Storage::disk($disk)->exists($fullPath)) {
            throw new InvalidArgumentException(__('validation.media_name_collision'));
        }

        $stored = Storage::disk($disk)->putFileAs(dirname($fullPath), $file, basename($fullPath), StorageOptions::forVisibility($visibility->value, $payload->customHeaders));

        if ($stored === false) {
            throw new RuntimeException(__('validation.media_store_failed'));
        }

        $detectedMime = $this->detectedMime($file);
        $realPath = $file->getRealPath();
        $dimensions = MediaMimeType::isImage($detectedMime) && is_string($realPath) && $realPath !== ''
            ? ImageDimensions::measure($realPath)
            : null;

        $media = $this->persistRow(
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
        $candidate = resolve(MediaFileNamer::class)->originalFileName(basename($storedPath));

        if ($candidate === '' || $candidate === basename($storedPath)) {
            return $storedPath;
        }

        $target = dirname($storedPath).'/'.$candidate;

        if (Storage::disk($disk)->exists($target)) {
            throw new InvalidArgumentException(__('validation.media_name_collision'));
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

    /**
     * Checksum the stored file (not the upload bytes, which may differ
     * after image normalization). Null when the file cannot be read.
     *
     * Delegates to {@see FileHash} so the streaming hash logic is
     * reusable outside the upload flow.
     */
    private function hashStoredFile(string $disk, string $fullPath): ?string
    {
        return FileHash::hash($disk, $fullPath);
    }

    private function guardFileName(string $filename): void
    {
        if (DisallowedExtensions::contains($filename)) {
            throw new InvalidArgumentException(__('validation.media_disallowed_extension'));
        }
    }

    /**
     * Enforce the global extension allowlist. Null disables it; an
     * explicit list (even empty) is enforced.
     */
    private function guardAllowedExtension(string $filename): void
    {
        $configured = config('media.limits.allowed_extensions');

        if (! is_array($configured)) {
            return;
        }

        $allowed = [];

        foreach ($configured as $extension) {
            if (is_string($extension) && $extension !== '') {
                $allowed[] = ltrim(strtolower($extension), '.');
            }
        }

        $final = strtolower(pathinfo($filename, PATHINFO_EXTENSION));

        if (! in_array($final, $allowed, true)) {
            throw new InvalidArgumentException(__('validation.media_extension_not_allowed'));
        }
    }

    /**
     * Reject files whose sniffed content mime is blocked or mismatches
     * the extension (e.g. PHP source renamed to .png).
     *
     * Runs for every entry point (HTTP and programmatic), unlike the
     * FormRequest rules which only cover HTTP uploads.
     */
    private function guardDetectedMime(UploadedFile $file): string
    {
        $realPath = $file->getRealPath();

        if (! is_string($realPath) || $realPath === '') {
            throw new InvalidArgumentException(__('validation.media_mime_mismatch'));
        }

        return MediaMimeType::detectOrFail($realPath, $file->getClientOriginalName());
    }

    /**
     * Enforce the configured size limit for the detected media type.
     *
     * Runs for every entry point so programmatic uploads cannot bypass the
     * limits that HTTP uploads get from the form request rules.
     */
    private function guardSize(UploadedFile $file, string $detectedMime): void
    {
        $limitBytes = FileSizeLimit::forMime($detectedMime);

        throw_if((int) $file->getSize() > $limitBytes, InvalidArgumentException::class, __('validation.max.file', [
            'attribute' => 'file',
            'max' => intdiv($limitBytes, 1024),
        ]));
    }

    /**
     * Reject images whose probed dimensions exceed the configured limits
     * before the GD/Imagick pipeline allocates memory.
     */
    private function guardImageDimensions(UploadedFile $file): void
    {
        $realPath = $file->getRealPath();

        if (! is_string($realPath) || $realPath === '') {
            return;
        }

        $detected = MediaMimeType::detect($realPath);

        if ($detected === null || ! MediaMimeType::isImage($detected)) {
            return;
        }

        $maxWidth = config()->integer('media.limits.image.max_width', 8000);
        $maxHeight = config()->integer('media.limits.image.max_height', 8000);
        $maxPixels = config()->integer('media.limits.image.max_pixels', 25000000);
        $dimensions = ImageDimensions::measure($realPath);

        if ($dimensions === null) {
            // Unverifiable dimensions are only safe when the type will never
            // be decoded. A decodable source could be a decompression bomb.
            throw_if(
                resolve(ConversionService::class)->supportsType($detected),
                InvalidArgumentException::class,
                __('validation.media_dimensions_exceeded')
            );

            return;
        }

        if (ImageDimensions::exceedsLimits($dimensions, $maxWidth, $maxHeight, $maxPixels)) {
            throw new InvalidArgumentException(__('validation.media_dimensions_exceeded'));
        }
    }

    /**
     * Run the configured malware scanner on the upload bytes.
     */
    private function scanForMalware(UploadedFile $file): void
    {
        $realPath = $file->getRealPath();

        if (! is_string($realPath) || $realPath === '') {
            throw new InvalidArgumentException(__('validation.media_mime_mismatch'));
        }

        try {
            resolve(MediaScanner::class)->scan($realPath);
        } catch (InvalidArgumentException $invalidArgumentException) {
            throw new InvalidArgumentException($invalidArgumentException->getMessage() !== '' ? $invalidArgumentException->getMessage() : __('validation.media_malware_detected'), $invalidArgumentException->getCode(), $invalidArgumentException);
        }
    }

    private function detectedMime(UploadedFile $file): string
    {
        $realPath = $file->getRealPath();

        if (is_string($realPath) && $realPath !== '') {
            $detected = MediaMimeType::detect($realPath);

            if (is_string($detected) && $detected !== '') {
                return $detected;
            }
        }

        return (string) $file->getMimeType();
    }

    /**
     * Enforce visibility alignment for original and conversion disks.
     *
     * Private media may never land on the public disk (directly reachable
     * via /storage); public media may never land on the private disk
     * (unreachable URL). Other resolvable disks stay allowed for either
     * visibility.
     */
    private function resolveConversionsDisk(MediaUploadPayload $payload, Model $model, string $disk): string
    {
        $perCallDisk = $payload->conversionsDisk;

        if (is_string($perCallDisk) && $perCallDisk !== '') {
            return $perCallDisk;
        }

        if ($model instanceof HasMedia) {
            $collection = $model->getMediaCollection($payload->collectionName);

            if ($collection instanceof MediaCollection && is_string($collection->conversionsDisk) && $collection->conversionsDisk !== '') {
                return $collection->conversionsDisk;
            }
        }

        $configuredDisk = config('media.storage.conversions_disk');

        return is_string($configuredDisk) && $configuredDisk !== '' ? $configuredDisk : $disk;
    }

    private function guardDiskAlignment(MediaVisibilityEnum $visibility, string $disk, string $conversionsDisk): void
    {
        if (! $this->diskResolves($disk)) {
            throw new RuntimeException(__('validation.media_store_failed'));
        }

        $publicDisk = config()->string('media.storage.disk', 'public');
        $privateDisk = config()->string('media.storage.private_disk', 'local');

        if ($visibility === MediaVisibilityEnum::Private && $disk === $publicDisk) {
            throw new RuntimeException(__('validation.media_store_failed'));
        }

        if ($visibility === MediaVisibilityEnum::Public && $disk === $privateDisk) {
            throw new RuntimeException(__('validation.media_store_failed'));
        }

        if (! $this->diskResolves($conversionsDisk)) {
            throw new RuntimeException(__('validation.media_store_failed'));
        }

        if ($visibility === MediaVisibilityEnum::Private && $conversionsDisk === $publicDisk) {
            throw new RuntimeException(__('validation.media_store_failed'));
        }

        if ($visibility === MediaVisibilityEnum::Public && $conversionsDisk === $privateDisk) {
            throw new RuntimeException(__('validation.media_store_failed'));
        }
    }

    private function diskResolves(string $disk): bool
    {
        try {
            Storage::disk($disk);

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    private function guardCollectionAcceptance(MediaUploadPayload $payload, Model $model, string $detectedMime): void
    {
        if (! $model instanceof HasMedia) {
            return;
        }

        $collection = $model->getMediaCollection($payload->collectionName);

        if (! $collection instanceof MediaCollection) {
            return;
        }

        if ($collection->acceptsMimeTypes !== [] && ! in_array($detectedMime, $collection->acceptsMimeTypes, true)) {
            throw new MediaCollectionRejectsFile(__('validation.media_not_accepted'));
        }

        if ($collection->acceptsExtensions !== []) {
            $finalExtension = strtolower(pathinfo($payload->file->getClientOriginalName(), PATHINFO_EXTENSION));

            if (! in_array($finalExtension, $collection->acceptsExtensions, true)) {
                throw new MediaCollectionRejectsFile(__('validation.media_not_accepted'));
            }
        }

        $acceptsFile = $collection->acceptsFile;

        if ($acceptsFile !== null) {
            $candidate = new File(
                name: $payload->file->getClientOriginalName(),
                size: (int) $payload->file->getSize(),
                mimeType: $detectedMime,
            );

            if ($acceptsFile($candidate, $model) !== true) {
                throw new MediaCollectionRejectsFile(__('validation.media_not_accepted'));
            }
        }
    }

    private function resolveDisk(MediaUploadPayload $payload, MediaVisibilityEnum $visibility, ?Model $model = null): string
    {
        if (is_string($payload->disk) && $payload->disk !== '') {
            return $payload->disk;
        }

        if ($model instanceof HasMedia) {
            $collection = $model->getMediaCollection($payload->collectionName);

            if ($collection instanceof MediaCollection && is_string($collection->disk) && $collection->disk !== '') {
                return $collection->disk;
            }
        }

        if ($visibility !== MediaVisibilityEnum::Public) {
            return config()->string('media.storage.private_disk', 'local');
        }

        return config()->string('media.storage.disk', 'public');
    }

    private function resolveVisibility(string $collectionName, ?Model $model = null): MediaVisibilityEnum
    {
        // Check model-registered collection first
        if ($model instanceof HasMedia) {
            $collection = $model->getMediaCollection($collectionName);

            if ($collection instanceof MediaCollection && $collection->visibility !== null) {
                return $collection->visibility === MediaVisibilityEnum::Public->value
                    ? MediaVisibilityEnum::Public
                    : MediaVisibilityEnum::Private;
            }
        }

        // Collections without a model definition default to private.
        return MediaVisibilityEnum::Private;
    }

    /**
     * Delete the oldest items beyond the collection size limit, if any.
     */
    private function enforceCollectionLimit(Model $model, string $collectionName): void
    {
        if (! $model instanceof HasMedia) {
            return;
        }

        $limit = $model->getMediaCollection($collectionName)?->collectionSizeLimit;

        if ($limit === null) {
            return;
        }

        $keepIds = Media::query()
            ->where('model_type', $model->getMorphClass())
            ->where('model_id', $model->getKey())
            ->where('collection_name', $collectionName)
            ->orderByDesc('id')
            ->limit($limit)
            ->pluck('id')
            ->all();

        $excess = Media::query()
            ->where('model_type', $model->getMorphClass())
            ->where('model_id', $model->getKey())
            ->where('collection_name', $collectionName)
            ->whereNotIn('id', $keepIds)
            ->get();

        foreach ($excess as $item) {
            resolve(DeleteMediaAction::class)->handle($item);
        }
    }

    private function isSingleFileCollection(string $collectionName, ?Model $model = null): bool
    {
        if ($model instanceof HasMedia) {
            $collection = $model->getMediaCollection($collectionName);

            if ($collection instanceof MediaCollection) {
                return $collection->singleFile;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $metadata
     *
     * @throws Throwable When the media row cannot be persisted.
     */
    private function persistRow(MediaUploadPayload $payload, Model $model, ?Model $uploader, string $disk, string $conversionsDisk, string $fullPath, string $mimeType, int $size, array $metadata): Media
    {
        $isSingle = $this->isSingleFileCollection($payload->collectionName, $model);

        try {
            // A custom file namer runs after the client-name guard, so the
            // final stored basename is checked again; the catch below
            // removes the stored file when it is rejected here.
            $this->guardFileName(basename($fullPath));
            // Capture the replaced state before save: getOriginal() is
            // synced on save, so it cannot be trusted for cleanup afterwards.
            $replacedFileName = null;
            $replacedDisk = null;
            $replacedConversionsDisk = null;
            $replacedResponsive = null;
            $media = DB::transaction(function () use ($payload, $model, $uploader, $disk, $conversionsDisk, $fullPath, $mimeType, $size, $metadata, $isSingle, &$replacedFileName, &$replacedDisk, &$replacedConversionsDisk, &$replacedResponsive): Media {
                $file = $payload->file;

                if ($isSingle) {
                    // Serialize concurrent single-file uploads through the
                    // owning row so two first uploads cannot both miss the
                    // collection lookup on engines without gap locks.
                    $model->newQueryWithoutScopes()
                        ->whereKey($model->getKey())
                        ->lockForUpdate()
                        ->first();

                    $existing = Media::query()
                        ->where('model_type', $model->getMorphClass())
                        ->where('model_id', $model->getKey())
                        ->where('collection_name', $payload->collectionName)
                        ->lockForUpdate()
                        ->first();

                    if ($existing !== null) {
                        $replacedFileName = $existing->file_name;
                        $replacedDisk = $existing->disk;
                        $replacedConversionsDisk = $existing->conversions_disk ?? $existing->disk;
                        $replacedResponsive = $existing->responsive_images;
                        $fileName = basename($fullPath);
                        $name = pathinfo($fileName, PATHINFO_FILENAME);

                        $existing->forceFill([
                            'name' => $name,
                            'file_name' => $fileName,
                            'disk' => $disk,
                            'conversions_disk' => $conversionsDisk,
                            'mime_type' => $mimeType,
                            'size' => $size,
                            'visibility' => $this->resolveVisibility($payload->collectionName, $model)->value,
                            'original_name' => $file->getClientOriginalName(),
                            'sha256' => $this->hashStoredFile($disk, $fullPath),
                            'metadata' => $metadata,
                            'manipulations' => $payload->manipulations,
                            'custom_properties' => $existing->custom_properties,
                            'generated_conversions' => (object) [],
                            'responsive_images' => (object) [],
                            'order_column' => $existing->order_column,
                        ]);

                        if ($uploader instanceof Model) {
                            $existing->uploadedBy()->associate($uploader);
                        }

                        $existing->save();

                        return $existing;
                    }
                }

                $nextOrder = 1;

                if (! $isSingle) {
                    // Lock the collection rows so concurrent uploads serialize
                    // on the max()+1 computation instead of colliding on the
                    // same order_column. An empty collection has no rows to
                    // lock; a first-upload collision at order 1 is tolerated
                    // by the oldest() tie-break in ordering queries.
                    Media::query()
                        ->where('model_type', $model->getMorphClass())
                        ->where('model_id', $model->getKey())
                        ->where('collection_name', $payload->collectionName)
                        ->lockForUpdate()
                        ->pluck('id');

                    $maxOrder = Media::query()
                        ->where('model_type', $model->getMorphClass())
                        ->where('model_id', $model->getKey())
                        ->where('collection_name', $payload->collectionName)
                        ->max('order_column');

                    $nextOrder = is_numeric($maxOrder) ? ((int) $maxOrder + 1) : 1;
                }

                $fileName = basename($fullPath);
                $name = pathinfo($fileName, PATHINFO_FILENAME);

                $media = Media::query()->forceCreate([
                    'collection_name' => $payload->collectionName,
                    'name' => $name,
                    'file_name' => $fileName,
                    'disk' => $disk,
                    'conversions_disk' => $conversionsDisk,
                    'mime_type' => $mimeType,
                    'size' => $size,
                    'visibility' => $this->resolveVisibility($payload->collectionName, $model)->value,
                    'original_name' => $file->getClientOriginalName(),
                    'sha256' => $this->hashStoredFile($disk, $fullPath),
                    'manipulations' => $payload->manipulations,
                    'generated_conversions' => (object) [],
                    'responsive_images' => (object) [],
                    'metadata' => $metadata,
                    'custom_properties' => null,
                    'order_column' => $nextOrder,
                ]);

                $media->model()->associate($model);

                if ($uploader instanceof Model) {
                    $media->uploadedBy()->associate($uploader);
                }

                $media->save();

                return $media;
            });
        } catch (Throwable $throwable) {
            try {
                Storage::disk($disk)->delete($fullPath);
            } catch (Throwable) {
                // Keep the original failure: an orphaned file is recoverable
                // through media:cleanup, a masked exception is not.
            }

            throw $throwable;
        }

        if ($isSingle && $media->wasChanged('file_name') && is_string($replacedFileName) && $replacedFileName !== $media->file_name) {
            $this->cleanupReplacedFiles(
                model: $model,
                media: $media,
                replacedFileName: $replacedFileName,
                replacedDisk: $replacedDisk,
                replacedConversionsDisk: $replacedConversionsDisk,
                replacedResponsive: $replacedResponsive,
                fallbackDisk: $disk,
            );
        }

        try {
            $this->enforceCollectionLimit($model, $payload->collectionName);
        } catch (Throwable) {
            // Limit enforcement is best-effort cleanup; the upload itself succeeded.
        }

        return $media;
    }

    /**
     * Remove the previous single-file original and derivatives after commit.
     *
     * Cleanup runs outside the upload transaction and never throws: once the
     * replacement row is committed, a storage failure must leave the old files
     * as orphans for media:cleanup instead of failing the upload or deleting
     * the new file.
     *
     * @param  array<string, array<int, array{path: string, size: int|null, placeholder?: string, color?: string}>>|null  $replacedResponsive
     */
    private function cleanupReplacedFiles(
        Model $model,
        Media $media,
        string $replacedFileName,
        ?string $replacedDisk,
        ?string $replacedConversionsDisk,
        ?array $replacedResponsive,
        string $fallbackDisk,
    ): void {
        $oldDisk = is_string($replacedDisk) ? $replacedDisk : $fallbackDisk;
        $oldConversionsDisk = is_string($replacedConversionsDisk) ? $replacedConversionsDisk : $fallbackDisk;

        try {
            $leftovers = [];
            $oldOriginalPath = $this->originalUploadPath($model, $media->collection_name, $replacedFileName);

            if (! Storage::disk($oldDisk)->delete($oldOriginalPath)) {
                $leftovers[] = $oldOriginalPath;
            }

            $derivedDirectory = $media->getDerivedConversionsDirectory();

            if (! Storage::disk($oldConversionsDisk)->deleteDirectory($derivedDirectory)) {
                $leftovers[] = $derivedDirectory;
            }

            $conversionsDirectory = $media->getConversionsDirectory();

            if (! Storage::disk($oldConversionsDisk)->deleteDirectory($conversionsDirectory)) {
                $leftovers[] = $conversionsDirectory;
            }

            foreach ($replacedResponsive ?? [] as $entries) {
                foreach ($entries as $responsiveEntry) {
                    $responsivePath = $responsiveEntry['path'];

                    if ($responsivePath === '') {
                        continue;
                    }

                    if (! Storage::disk($oldConversionsDisk)->delete($responsivePath)) {
                        $leftovers[] = $responsivePath;
                    }
                }
            }

            if ($leftovers !== []) {
                Log::warning('Media replacement cleanup incomplete.', [
                    'media_id' => $media->getKey(),
                    'old_disk' => $oldDisk,
                    'paths' => $leftovers,
                ]);
            }
        } catch (Throwable $throwable) {
            Log::warning('Media replacement cleanup failed.', [
                'media_id' => $media->getKey(),
                'old_disk' => $oldDisk,
                'error' => $throwable->getMessage(),
            ]);
        }
    }
}
