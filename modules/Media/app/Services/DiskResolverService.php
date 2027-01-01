<?php

declare(strict_types=1);

namespace Modules\Media\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Enums\MediaVisibility;
use Modules\Media\MediaCollections\MediaCollection;
use Modules\Media\Models\Media;
use Modules\Media\Payloads\V1\MediaUploadPayload;
use RuntimeException;
use Throwable;

/**
 * Chooses visibility and disks for one upload.
 *
 * The precedence is per-call payload, then collection definition, then
 * config. Extracted from UploadMediaAction without behavior change.
 */
final readonly class DiskResolverService
{
    /**
     * Visibility for the target collection.
     *
     * Collections without a model definition default to private.
     */
    public function resolveVisibility(string $collectionName, ?Model $model = null): MediaVisibility
    {
        // Check model-registered collection first
        if ($model instanceof HasMedia) {
            $collection = $model->getMediaCollection($collectionName);

            if ($collection instanceof MediaCollection && $collection->visibility !== null) {
                return $collection->visibility === MediaVisibility::Public->value
                    ? MediaVisibility::Public
                    : MediaVisibility::Private;
            }
        }

        // Collections without a model definition default to private.
        return MediaVisibility::Private;
    }

    /**
     * Original disk for the upload.
     *
     * @return string The resolved disk name.
     */
    public function resolveDisk(MediaUploadPayload $payload, MediaVisibility $visibility, ?Model $model = null): string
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

        if ($visibility !== MediaVisibility::Public) {
            return config()->string('media.storage.private_disk', 'local');
        }

        return config()->string('media.storage.disk', 'public');
    }

    /**
     * Disk for generated conversions of the upload.
     *
     * @return string The resolved conversions disk name.
     */
    public function resolveConversionsDisk(MediaUploadPayload $payload, Model $model, string $disk): string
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

    /**
     * Reject visibility and disk combinations that cannot be served.
     *
     * Private media may never land on the public disk because it is directly
     * reachable. Public media may never land on the private disk because its
     * URL is unreachable. Other resolvable disks stay allowed.
     *
     * @throws RuntimeException When a disk does not resolve or the pairing is unsafe.
     */
    public function guardDiskAlignment(MediaVisibility $visibility, string $disk, string $conversionsDisk): void
    {
        if (! $this->diskResolves($disk)) {
            throw new RuntimeException(__('validation.media_store_failed'));
        }

        $publicDisk = config()->string('media.storage.disk', 'public');
        $privateDisk = config()->string('media.storage.private_disk', 'local');

        if ($visibility === MediaVisibility::Private && $disk === $publicDisk) {
            throw new RuntimeException(__('validation.media_store_failed'));
        }

        if ($visibility === MediaVisibility::Public && $disk === $privateDisk) {
            throw new RuntimeException(__('validation.media_store_failed'));
        }

        if (! $this->diskResolves($conversionsDisk)) {
            throw new RuntimeException(__('validation.media_store_failed'));
        }

        if ($visibility === MediaVisibility::Private && $conversionsDisk === $publicDisk) {
            throw new RuntimeException(__('validation.media_store_failed'));
        }

        if ($visibility === MediaVisibility::Public && $conversionsDisk === $privateDisk) {
            throw new RuntimeException(__('validation.media_store_failed'));
        }
    }

    /**
     * Storage path for an original upload.
     *
     * Resolved through the path generator. The probe is an unsaved carrier
     * that is never persisted, and the directory part must not depend on the
     * file name, so callers may pass a candidate name.
     *
     * @throws RuntimeException When the path generator returns no path.
     */
    public function originalUploadPath(Model $model, string $collectionName, string $fileName): string
    {
        $probe = new Media;
        $probe->forceFill([
            'model_type'      => $model->getMorphClass(),
            'model_id'        => $model->getKey(),
            'collection_name' => $collectionName,
            'file_name'       => $fileName,
        ]);

        $path = $probe->getPath();

        throw_unless(is_string($path) && $path !== '', RuntimeException::class, __('validation.media_store_failed'));

        return $path;
    }

    private function diskResolves(string $disk): bool
    {
        try {
            Storage::disk($disk);

            return true;
        } catch (Throwable $throwable) {
            $disks = config()->array('filesystems.disks');
            $diskConfig = $disks[$disk] ?? [];
            $driver = is_array($diskConfig) ? ($diskConfig['driver'] ?? null) : null;

            if ($driver === 's3') {
                // The adapter is optional (see composer suggest). A missing
                // package and an invalid bucket, region, or endpoint both land
                // here, so point at both causes instead of assuming one.
                Log::warning('An S3 disk could not be resolved. The s3 driver requires league/flysystem-aws-s3-v3; verify the bucket, region, endpoint, and credentials configuration.', [
                    'disk'      => $disk,
                    'exception' => $throwable,
                ]);
            }

            return false;
        }
    }
}
