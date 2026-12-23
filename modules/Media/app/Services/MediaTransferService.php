<?php

declare(strict_types=1);

namespace Modules\Media\Services;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Contracts\MediaAdder;
use Modules\Media\Models\Media;
use Modules\Media\Support\TemporaryFiles;
use RuntimeException;

/**
 * Copies and moves media between owning models.
 *
 * The copy runs through the target model's adder, so the target collection
 * rules and conversions apply exactly like a fresh upload.
 */
final readonly class MediaTransferService
{
    /**
     * Duplicate one media item onto another model.
     *
     * The source item is kept intact. Name and custom properties and
     * manipulations and uploader are transferred to the copy.
     *
     * @param Media                          $media             Source media item.
     * @param Model                          $target            Model that receives the copy.
     * @param string                         $collection        Target collection name.
     * @param string|null                    $disk              Target disk or null for the adder default.
     * @param string|null                    $fileName          Stored file name or null to keep the source name.
     * @param Closure(MediaAdder): void|null $fileAdderCallback Optional adder customization from the caller.
     *
     * @throws RuntimeException When the target has no media contract or the source file cannot be read or stored.
     */
    public function copy(Media $media, Model $target, string $collection = 'default', ?string $disk = null, ?string $fileName = null, ?Closure $fileAdderCallback = null): Media
    {
        throw_unless($target instanceof HasMedia, RuntimeException::class, 'Target model must implement HasMedia.');
        // Reject before the source is materialized: an unsaved target only
        // queues a placeholder, so the copy would fail after the temp work.
        throw_unless($target->exists, RuntimeException::class, 'Target model must be saved before transferring media.');

        $sourcePath = $media->getPath();
        throw_unless(is_string($sourcePath) && $sourcePath !== '', RuntimeException::class, 'Media path is missing.');

        $stream = resolve(MediaStorageService::class)->readStream($media, $sourcePath);
        throw_unless(is_resource($stream), RuntimeException::class, 'Media file could not be read.');

        $tempPath = TemporaryFiles::create('media-copy');

        try {
            TemporaryFiles::writeStream($stream, $tempPath);
            fclose($stream);

            $adder = $target->addMedia(new UploadedFile($tempPath, $fileName ?? $media->file_name, $media->mime_type, null, true))
                ->usingName($media->name)
                ->withCustomProperties(is_array($media->custom_properties) ? $media->custom_properties : [])
                ->withManipulations(is_array($media->manipulations) ? $media->manipulations : []);

            if ($fileAdderCallback instanceof Closure) {
                $fileAdderCallback($adder);
            }

            $copied = $adder->toMediaCollection($collection, $disk);
            throw_unless($copied->exists, RuntimeException::class, 'Copying the media did not produce a media record.');

            if ($media->uploaded_by_type !== null && $media->uploaded_by_id !== null) {
                $copied->forceFill([
                    'uploaded_by_type' => $media->uploaded_by_type,
                    'uploaded_by_id'   => $media->uploaded_by_id,
                ])->save();
            }

            return $copied->fresh() ?? $copied;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }

            TemporaryFiles::delete($tempPath);
        }
    }

    /**
     * Move one media item to another model.
     *
     * The source item is deleted after the copy succeeds.
     *
     * @param Media                          $media             Source media item.
     * @param Model                          $target            Model that receives the media.
     * @param string                         $collection        Target collection name.
     * @param string|null                    $disk              Target disk or null for the adder default.
     * @param string|null                    $fileName          Stored file name or null to keep the source name.
     * @param Closure(MediaAdder): void|null $fileAdderCallback Optional adder customization from the caller.
     *
     * @throws RuntimeException When the target has no media contract or the source file cannot be read or stored.
     */
    public function move(Media $media, Model $target, string $collection = 'default', ?string $disk = null, ?string $fileName = null, ?Closure $fileAdderCallback = null): Media
    {
        $moved = $this->copy($media, $target, $collection, $disk, $fileName, $fileAdderCallback);
        $media->delete();

        return $moved;
    }
}
