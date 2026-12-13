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
use Modules\Media\Conversions\Manipulations;
use Modules\Media\Enums\MediaType;
use Modules\Media\Enums\MediaVisibilityEnum;
use Modules\Media\Events\MediaCreated;
use Modules\Media\Events\MediaProcessingFailed;
use Modules\Media\Events\MediaUploaded;
use Modules\Media\Jobs\ProcessMediaJob;
use Modules\Media\MediaCollections\File;
use Modules\Media\MediaCollections\MediaCollection;
use Modules\Media\Models\Media;
use Modules\Media\Payloads\V1\MediaUploadPayload;
use Modules\Media\Services\ConversionGenerator;
use Modules\Media\Support\Detection\AnimatedImage;
use Modules\Media\Support\Detection\FileHash;
use Modules\Media\Support\Detection\ImageDimensions;
use Modules\Media\Support\Detection\MediaMimeType;
use Modules\Media\Support\DisallowedExtensions;
use Modules\Media\Support\FileNamer\MediaFileNamer;
use Modules\Media\Support\Scanners\MediaScanner;
use Modules\Media\Support\StorageOptions;
use RuntimeException;
use Throwable;

/**
 * Store an uploaded file on the configured disk and persist a Media row.
 *
 * Decodable images are normalized through the first-party image pipeline:
 * EXIF orientation is applied and the file is re-encoded as WebP, so the
 * persisted mime_type and size always describe the processed file. Files
 * outside the processable set are stored untouched.
 */
final readonly class UploadMediaAction
{
    /**
     * MIME types the GD/Imagick pipeline is able to decode.
     */
    private const array PROCESSABLE_MIMES = ['image/jpeg', 'image/png', 'image/gif', 'image/bmp', 'image/webp'];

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

        if ($payload->preservingOriginal) {
            return $this->dispatchUploaded($this->storeRaw($payload, $model, $uploader), $payload);
        }

        $realPath = $payload->file->getRealPath();

        // Animated containers must keep every frame: the GD pipeline would
        // silently keep only the first one.
        if (is_string($realPath) && $realPath !== '' && AnimatedImage::fromPath($realPath)) {
            return $this->dispatchUploaded($this->storeRaw($payload, $model, $uploader), $payload);
        }

        if (! in_array((string) $payload->file->getMimeType(), self::PROCESSABLE_MIMES, true)) {
            return $this->dispatchUploaded($this->storeRaw($payload, $model, $uploader), $payload);
        }

        try {
            return $this->dispatchUploaded($this->storeProcessedImage($payload, $model, $uploader), $payload);
        } catch (ImageException) {
            // Undecodable bytes that still passed extension validation are
            // stored untouched rather than failing the whole upload.
            return $this->dispatchUploaded($this->storeRaw($payload, $model, $uploader), $payload);
        }
    }

    /**
     * Announce a finished upload to listeners.
     *
     * @param  array{media: Media, url: string|null}  $result
     * @return array{media: Media, url: string|null}
     */
    private function dispatchUploaded(array $result, MediaUploadPayload $payload): array
    {
        event(new MediaUploaded($result['media']));
        event(new MediaCreated($result['media']));

        $this->dispatchConversions($result['media'], $payload->onQueue);

        return $result;
    }

    private function dispatchConversions(Media $media, ?string $queue = null): void
    {
        if (! str_starts_with($media->mime_type, 'image/')) {
            $media->markProcessed();

            return;
        }

        // Check model-driven conversions first
        $modelConversions = null;

        if ($media->model_type !== null && $media->model_id !== null) {
            $modelClass = $media->model_type;

            if ($modelClass !== '' && class_exists($modelClass) && is_a($modelClass, Model::class, true)) {
                /** @var class-string<Model> $modelClass */
                $model = $modelClass::query()->whereKey($media->model_id)->first();

                if ($model instanceof HasMedia) {
                    $conversions = $model->getMediaConversions($media);

                    if ($conversions !== []) {
                        $modelConversions = $conversions;
                    }
                }
            }
        }

        $wantsResponsive = $media->wantsResponsiveImages();

        if ($modelConversions !== null || $wantsResponsive || $queue !== null) {
            $queueName = $queue ?? (config()->boolean('media.queue', false) ? 'default' : null);

            if ($queueName !== null) {
                $media->markPending();
                dispatch(new ProcessMediaJob($media->id))->onQueue($queueName)->afterCommit();

                return;
            }

            $media->markProcessing();
            $processingErrors = [];

            if ($modelConversions !== null) {
                try {
                    // For model-driven, generate via service but respect performOnCollections
                    resolve(ConversionGenerator::class)->generate($media);
                } catch (Throwable $exception) {
                    Log::warning('Media conversions failed.', ['media_id' => $media->id, 'error' => $exception->getMessage()]);
                    event(new MediaProcessingFailed($media, $exception->getMessage()));
                    $processingErrors[] = $exception->getMessage();
                }
            }

            if ($wantsResponsive) {
                try {
                    resolve(GenerateResponsiveImagesAction::class)->handle($media);
                } catch (Throwable $exception) {
                    Log::warning('Media responsive images failed.', ['media_id' => $media->id, 'error' => $exception->getMessage()]);
                    event(new MediaProcessingFailed($media, $exception->getMessage()));
                    $processingErrors[] = $exception->getMessage();
                }
            }

            if ($processingErrors === []) {
                $media->markProcessed();
            } else {
                $media->markProcessingFailed(implode('; ', $processingErrors));
            }

            return;
        }

        $media->markProcessed();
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
    private function storeProcessedImage(MediaUploadPayload $payload, Model $model, ?Model $uploader = null): array
    {
        $visibility = $this->resolveVisibility($payload->collectionName, $model);
        $disk = $this->resolveDisk($payload, $visibility, $model);
        $this->guardDiskAlignment($visibility, $disk, $payload->conversionsDisk);
        $image = Image::fromUpload($payload->file)->orient()->optimize();
        $image = Manipulations::apply($image, $payload->manipulations);

        $storedPath = $image->store(dirname($this->originalUploadPath($model, $payload->collectionName, $payload->file->hashName())), $disk, StorageOptions::forVisibility($visibility->value, $payload->customHeaders));

        throw_if($storedPath === false, ImageException::class, 'The processed image could not be stored.');

        try {
            $fullPath = $this->applyFileNamer($storedPath, $disk);
        } catch (Throwable $throwable) {
            Storage::disk($disk)->delete($storedPath);

            throw $throwable;
        }

        /** @var array<string, mixed> $meta */
        $meta = array_filter([
            'width' => $image->width(),
            'height' => $image->height(),
        ]);

        $media = $this->persistRow(
            payload: $payload,
            model: $model,
            uploader: $uploader,
            disk: $disk,
            fullPath: $fullPath,
            mimeType: $image->mimeType(),
            size: (int) Storage::disk($disk)->size($fullPath),
            meta: $meta,
        );

        return ['media' => $media, 'url' => $media->url()];
    }

    /**
     * @return array{media: Media, url: string|null}
     */
    private function storeRaw(MediaUploadPayload $payload, Model $model, ?Model $uploader = null): array
    {
        $visibility = $this->resolveVisibility($payload->collectionName, $model);
        $disk = $this->resolveDisk($payload, $visibility, $model);
        $this->guardDiskAlignment($visibility, $disk, $payload->conversionsDisk);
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
            fullPath: $fullPath,
            mimeType: $detectedMime,
            size: (int) $file->getSize(),
            meta: $dimensions ?? [],
        );

        return ['media' => $media, 'url' => $media->url()];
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
        $configured = config('media.allowed_extensions');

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

        $detected = MediaMimeType::detect($realPath);

        if ($detected === null) {
            throw new InvalidArgumentException(__('validation.media_mime_mismatch'));
        }

        if (MediaMimeType::isBlocked($detected)) {
            throw new InvalidArgumentException(__('validation.media_disallowed_extension'));
        }

        $extension = strtolower(pathinfo($file->getClientOriginalName(), PATHINFO_EXTENSION));

        if ($extension !== '' && ! MediaMimeType::extensionMatchesMime($extension, $detected)) {
            throw new InvalidArgumentException(__('validation.media_mime_mismatch'));
        }

        return $detected;
    }

    /**
     * Enforce the configured size limit for the detected media type.
     *
     * Runs for every entry point so programmatic uploads cannot bypass the
     * limits that HTTP uploads get from the form request rules.
     */
    private function guardSize(UploadedFile $file, string $detectedMime): void
    {
        $limitKb = $this->sizeLimitFor($detectedMime);
        $sizeKb = ((int) $file->getSize()) / 1024;

        throw_if($sizeKb > $limitKb, InvalidArgumentException::class, __('validation.max.file', [
            'attribute' => 'file',
            'max' => $limitKb,
        ]));
    }

    private function sizeLimitFor(string $detectedMime): int
    {
        $byType = config()->array('media.max_size_by_type', []);
        $type = MediaType::fromMime($detectedMime)->value;
        $configured = $byType[$type] ?? null;

        if (is_numeric($configured) && (int) $configured > 0) {
            return (int) $configured;
        }

        return config()->integer('media.max_size', 2048);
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

        $maxWidth = config()->integer('media.image.max_width', 8000);
        $maxHeight = config()->integer('media.image.max_height', 8000);
        $maxPixels = config()->integer('media.image.max_pixels', 25000000);

        if (ImageDimensions::exceedsLimits($realPath, $maxWidth, $maxHeight, $maxPixels)) {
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
     * Enforce strict private/public storage alignment.
     *
     * Explicit disk overrides must reference a configured filesystem disk.
     * Private media may never land on the public disk (directly reachable
     * via /storage); public media may never land on the private disk
     * (unreachable URL). Third-party disks (e.g. s3) stay allowed for
     * either visibility.
     */
    private function guardDiskAlignment(MediaVisibilityEnum $visibility, string $disk, ?string $conversionsDisk): void
    {
        if (! $this->diskResolves($disk)) {
            throw new RuntimeException(__('validation.media_store_failed'));
        }

        $publicDisk = config()->string('media.disk', 'public');
        $privateDisk = config()->string('media.private_disk', 'local');

        if ($visibility === MediaVisibilityEnum::Private && $disk === $publicDisk) {
            throw new RuntimeException(__('validation.media_store_failed'));
        }

        if ($visibility === MediaVisibilityEnum::Public && $disk === $privateDisk) {
            throw new RuntimeException(__('validation.media_store_failed'));
        }

        if (is_string($conversionsDisk) && $conversionsDisk !== '') {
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
            throw new InvalidArgumentException(__('validation.media_not_accepted'));
        }

        if ($collection->acceptsExtensions !== []) {
            $finalExtension = strtolower(pathinfo($payload->file->getClientOriginalName(), PATHINFO_EXTENSION));

            if (! in_array($finalExtension, $collection->acceptsExtensions, true)) {
                throw new InvalidArgumentException(__('validation.media_not_accepted'));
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
                throw new InvalidArgumentException(__('validation.media_not_accepted'));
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
            return config()->string('media.private_disk', 'local');
        }

        return config()->string('media.disk', 'public');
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
     * @param  array<string, mixed>  $meta
     *
     * @throws Throwable When the media row cannot be persisted.
     */
    private function persistRow(MediaUploadPayload $payload, Model $model, ?Model $uploader, string $disk, string $fullPath, string $mimeType, int $size, array $meta): Media
    {
        $isSingle = $this->isSingleFileCollection($payload->collectionName, $model);
        $configuredDisk = config('media.conversions_disk_name');
        $perCallDisk = $payload->conversionsDisk;
        $collectionConversionsDisk = null;

        if ($model instanceof HasMedia) {
            $collection = $model->getMediaCollection($payload->collectionName);

            if ($collection instanceof MediaCollection && is_string($collection->conversionsDisk) && $collection->conversionsDisk !== '') {
                $collectionConversionsDisk = $collection->conversionsDisk;
            }
        }

        $conversionsDisk = is_string($perCallDisk) && $perCallDisk !== ''
            ? $perCallDisk
            : ($collectionConversionsDisk ?? (is_string($configuredDisk) && $configuredDisk !== '' ? $configuredDisk : $disk));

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
            $media = DB::transaction(function () use ($payload, $model, $uploader, $disk, $conversionsDisk, $fullPath, $mimeType, $size, $meta, $isSingle, &$replacedFileName, &$replacedDisk, &$replacedConversionsDisk, &$replacedResponsive): Media {
                $file = $payload->file;

                if ($isSingle) {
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

                        $existing->fill([
                            'name' => $name,
                            'file_name' => $fileName,
                            'disk' => $disk,
                            'conversions_disk' => $conversionsDisk,
                            'mime_type' => $mimeType,
                            'size' => $size,
                            'visibility' => $this->resolveVisibility($payload->collectionName, $model)->value,
                            'original_name' => $file->getClientOriginalName(),
                            'sha256' => $this->hashStoredFile($disk, $fullPath),
                            'meta' => $meta,
                            'manipulations' => $payload->manipulations,
                            'custom_properties' => $existing->custom_properties,
                            'generated_conversions' => [],
                            'responsive_images' => [],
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
                    $maxOrder = Media::query()
                        ->where('model_type', $model->getMorphClass())
                        ->where('model_id', $model->getKey())
                        ->where('collection_name', $payload->collectionName)
                        ->max('order_column');

                    $nextOrder = is_numeric($maxOrder) ? ((int) $maxOrder + 1) : 1;
                }

                $fileName = basename($fullPath);
                $name = pathinfo($fileName, PATHINFO_FILENAME);

                $media = Media::query()->create([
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
                    'generated_conversions' => [],
                    'responsive_images' => [],
                    'meta' => $meta,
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

            // Clean up replaced files after successful single_file replacement,
            // using the pre-save snapshot (disks may have changed too).
            if ($isSingle && $media->wasChanged('file_name') && is_string($replacedFileName) && $replacedFileName !== $media->file_name) {
                $oldDisk = is_string($replacedDisk) ? $replacedDisk : $disk;
                $oldConversionsDisk = is_string($replacedConversionsDisk) ? $replacedConversionsDisk : $disk;

                Storage::disk($oldDisk)->delete($this->originalUploadPath($model, $media->collection_name, $replacedFileName));
                Storage::disk($oldConversionsDisk)->deleteDirectory($media->getDerivedConversionsDirectory());
                Storage::disk($oldConversionsDisk)->deleteDirectory($media->getConversionsDirectory());

                if ($replacedResponsive !== null) {
                    foreach ($replacedResponsive as $info) {
                        $path = $info['path'];

                        if ($path === '') {
                            continue;
                        }

                        Storage::disk($oldConversionsDisk)->delete($path);
                    }
                }
            }

            try {
                $this->enforceCollectionLimit($model, $payload->collectionName);
            } catch (Throwable) {
                // Limit enforcement is best-effort cleanup; the upload itself succeeded.
            }

            return $media;
        } catch (Throwable $throwable) {
            Storage::disk($disk)->delete($fullPath);

            throw $throwable;
        }
    }
}
