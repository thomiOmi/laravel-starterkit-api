<?php

declare(strict_types=1);

namespace Modules\Media\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Actions\DeleteMediaAction;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\MediaCollections\MediaCollection;
use Modules\Media\Models\Media;
use Modules\Media\Payloads\V1\MediaUploadPayload;
use Modules\Media\Support\Detection\FileHash;
use Throwable;

/**
 * Persists the stored file descriptor as a media row.
 *
 * Owns the single-file replacement and collection limit bookkeeping that
 * used to live inside UploadMediaAction. Extracted without behavior change.
 */
final readonly class MediaRecordService
{
    public function __construct(
        private DiskResolverService $diskResolver,
        private UploadGuardService $uploadGuard,
    ) {}

    /**
     * Persist one stored file as a media row.
     *
     * @param array<string, mixed> $metadata
     *
     * @throws Throwable When the media row cannot be persisted. The stored
     *                   file is removed again so no orphan is left behind.
     */
    public function persistRow(MediaUploadPayload $payload, Model $model, ?Model $uploader, string $disk, string $conversionsDisk, string $fullPath, string $mimeType, int $size, array $metadata): Media
    {
        $isSingle = $this->isSingleFileCollection($payload->collectionName, $model);

        try {
            // A custom file namer runs after the client-name guard, so the
            // final stored basename is checked again; the catch below
            // removes the stored file when it is rejected here.
            $this->uploadGuard->guardFileName(basename($fullPath));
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
                        $replacedConversionsDisk = $existing->getConversionsDisk();
                        $replacedResponsive = $existing->responsive_images;
                        $fileName = basename($fullPath);
                        $name = pathinfo($fileName, PATHINFO_FILENAME);

                        $existing->forceFill([
                            'name'                  => $name,
                            'file_name'             => $fileName,
                            'disk'                  => $disk,
                            'conversions_disk'      => $conversionsDisk,
                            'mime_type'             => $mimeType,
                            'size'                  => $size,
                            'visibility'            => $this->diskResolver->resolveVisibility($payload->collectionName, $model)->value,
                            'original_name'         => $file->getClientOriginalName(),
                            'sha256'                => $this->hashStoredFile($disk, $fullPath),
                            'metadata'              => $metadata,
                            'manipulations'         => $payload->manipulations,
                            'custom_properties'     => $existing->custom_properties,
                            'generated_conversions' => (object) [],
                            'responsive_images'     => (object) [],
                            'order_column'          => $existing->order_column,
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
                    'collection_name'       => $payload->collectionName,
                    'name'                  => $name,
                    'file_name'             => $fileName,
                    'disk'                  => $disk,
                    'conversions_disk'      => $conversionsDisk,
                    'mime_type'             => $mimeType,
                    'size'                  => $size,
                    'visibility'            => $this->diskResolver->resolveVisibility($payload->collectionName, $model)->value,
                    'original_name'         => $file->getClientOriginalName(),
                    'sha256'                => $this->hashStoredFile($disk, $fullPath),
                    'manipulations'         => $payload->manipulations,
                    'generated_conversions' => (object) [],
                    'responsive_images'     => (object) [],
                    'metadata'              => $metadata,
                    'custom_properties'     => null,
                    'order_column'          => $nextOrder,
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
            $cleanup = function () use ($model, $media, $replacedFileName, $replacedDisk, $replacedConversionsDisk, $replacedResponsive, $disk): void {
                $this->cleanupReplacedFiles(
                    model: $model,
                    media: $media,
                    replacedFileName: $replacedFileName,
                    replacedDisk: $replacedDisk,
                    replacedConversionsDisk: $replacedConversionsDisk,
                    replacedResponsive: $replacedResponsive,
                    fallbackDisk: $disk,
                );
            };

            // Inside an outer transaction the row change is not durable yet:
            // deleting the replaced files now would lose them on rollback.
            if (DB::transactionLevel() > 0) {
                DB::afterCommit($cleanup);
            } else {
                $cleanup();
            }
        }

        try {
            $this->enforceCollectionLimit($model, $payload->collectionName);
        } catch (Throwable) {
            // Limit enforcement is best-effort cleanup; the upload itself succeeded.
        }

        return $media;
    }

    /**
     * Checksum the stored file.
     *
     * The stored bytes may differ from the upload bytes after normalization.
     * Returns null when the file cannot be read.
     */
    private function hashStoredFile(string $disk, string $fullPath): ?string
    {
        return FileHash::hash($disk, $fullPath);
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
            ->whereKeyNot($keepIds)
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
     * Remove the previous single-file original and derivatives after commit.
     *
     * Cleanup runs outside the upload transaction and never throws. Once the
     * replacement row is committed, a storage failure must leave the old files
     * as orphans for media:cleanup instead of failing the upload.
     *
     * @param array<string, array<int, array{path: string, size: int|null, placeholder?: string, color?: string}>>|null $replacedResponsive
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
            $oldOriginalPath = $this->diskResolver->originalUploadPath($model, $media->collection_name, $replacedFileName);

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
                    'paths'    => $leftovers,
                ]);
            }
        } catch (Throwable $throwable) {
            Log::warning('Media replacement cleanup failed.', [
                'media_id' => $media->getKey(),
                'old_disk' => $oldDisk,
                'error'    => $throwable->getMessage(),
            ]);
        }
    }
}
