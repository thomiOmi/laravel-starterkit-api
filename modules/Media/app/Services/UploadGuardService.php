<?php

declare(strict_types=1);

namespace Modules\Media\Services;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Exceptions\MediaCollectionRejectsFile;
use Modules\Media\Exceptions\MediaUploadRejected;
use Modules\Media\MediaCollections\File;
use Modules\Media\MediaCollections\MediaCollection;
use Modules\Media\Payloads\V1\MediaUploadPayload;
use Modules\Media\Support\Detection\ImageDimensions;
use Modules\Media\Support\Detection\MediaMimeType;
use Modules\Media\Support\Guards\DisallowedExtensions;
use Modules\Media\Support\Limits\FileSizeLimit;
use Modules\Media\Support\MediaManager;
use RuntimeException;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Guards that run before an upload is stored.
 *
 * Every entry point runs these guards, HTTP and programmatic alike, so a
 * programmatic upload cannot bypass the limits HTTP uploads get from form
 * requests. Extracted from UploadMediaAction without behavior change.
 */
final readonly class UploadGuardService
{
    /**
     * Reject file names with a disallowed extension.
     *
     * @throws MediaUploadRejected When the extension is disallowed.
     */
    public function guardFileName(string $filename): void
    {
        if (DisallowedExtensions::contains($filename)) {
            throw new MediaUploadRejected(__('validation.media_disallowed_extension'));
        }
    }

    /**
     * Enforce the global extension allowlist.
     *
     * Null disables it. An explicit list, even an empty one, is enforced.
     *
     * @throws MediaUploadRejected When the extension is not allowed.
     */
    public function guardAllowedExtension(string $filename): void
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
            throw new MediaUploadRejected(__('validation.media_extension_not_allowed'));
        }
    }

    /**
     * Sniff the upload content and reject blocked or mismatched types.
     *
     * @throws MediaUploadRejected When the path is unreadable or the mime mismatches.
     */
    public function guardDetectedMime(UploadedFile $file): string
    {
        $realPath = $file->getRealPath();

        if (! is_string($realPath) || $realPath === '') {
            throw new MediaUploadRejected(__('validation.media_mime_mismatch'));
        }

        return MediaMimeType::detectOrFail($realPath, $file->getClientOriginalName());
    }

    /**
     * Enforce the configured size limit for the detected media type.
     *
     * @throws MediaUploadRejected When the file exceeds the limit.
     */
    public function guardSize(UploadedFile $file, string $detectedMime): void
    {
        $limitBytes = FileSizeLimit::forMime($detectedMime);

        throw_if((int) $file->getSize() > $limitBytes, MediaUploadRejected::class, __('validation.max.file', [
            'attribute' => 'file',
            'max'       => intdiv($limitBytes, 1024),
        ]));
    }

    /**
     * Reject images whose probed dimensions exceed the configured limits.
     *
     * Runs before the image pipeline allocates memory.
     *
     * @throws MediaUploadRejected When the dimensions exceed the limits.
     */
    public function guardImageDimensions(UploadedFile $file): void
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
                MediaUploadRejected::class,
                __('validation.media_dimensions_exceeded'),
            );

            return;
        }

        if (ImageDimensions::exceedsLimits($dimensions, $maxWidth, $maxHeight, $maxPixels)) {
            throw new MediaUploadRejected(__('validation.media_dimensions_exceeded'));
        }
    }

    /**
     * Run the configured malware scanner on the upload bytes.
     *
     * @throws MediaUploadRejected When the scanner rejects the file.
     */
    public function scanForMalware(UploadedFile $file): void
    {
        $realPath = $file->getRealPath();

        if (! is_string($realPath) || $realPath === '') {
            throw new MediaUploadRejected(__('validation.media_mime_mismatch'));
        }

        try {
            resolve(MediaManager::class)->scanner()->scan($realPath);
        } catch (InvalidArgumentException $invalidArgumentException) {
            throw new MediaUploadRejected($invalidArgumentException->getMessage() !== '' ? $invalidArgumentException->getMessage() : __('validation.media_malware_detected'), $invalidArgumentException->getCode(), $invalidArgumentException);
        } catch (RuntimeException $runtimeException) {
            // A missing or invalid scanner is a service outage, not a bad
            // upload: answer 503 so the client learns what happened.
            throw new HttpException(Response::HTTP_SERVICE_UNAVAILABLE, __('validation.media_unavailable'), $runtimeException);
        }
    }

    /**
     * Best-effort mime detection for storing metadata.
     *
     * Falls back to the client-reported mime when sniffing finds nothing.
     */
    public function detectedMime(UploadedFile $file): string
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
     * Enforce the target collection acceptance rules.
     *
     * @throws MediaCollectionRejectsFile When the collection rejects the file.
     */
    public function guardCollectionAcceptance(MediaUploadPayload $payload, Model $model, string $detectedMime): void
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
}
