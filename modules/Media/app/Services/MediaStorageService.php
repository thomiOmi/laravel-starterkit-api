<?php

declare(strict_types=1);

namespace Modules\Media\Services;

use Illuminate\Filesystem\FilesystemAdapter;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Models\Media;
use RuntimeException;

/**
 * One entry point for reading and writing media files.
 *
 * Centralizes disk selection so originals and derivatives resolve the same
 * way across uploads, transfers, deletion, and cleanup.
 */
final readonly class MediaStorageService
{
    /**
     * Disk that holds the file.
     *
     * @param  Media  $media  Media row that owns the file.
     * @param  bool  $conversion  True for a derivative file.
     */
    public function diskFor(Media $media, bool $conversion = false): FilesystemAdapter
    {
        $name = $conversion ? ($media->conversions_disk ?? $media->disk) : $media->disk;

        return Storage::disk($name);
    }

    /**
     * Whether the file exists on the matching disk.
     */
    public function exists(Media $media, string $path, bool $conversion = false): bool
    {
        return $this->diskFor($media, $conversion)->exists($path);
    }

    /**
     * Open a readable stream for the file.
     *
     * @return resource|null The stream resource, or null when the file is missing.
     */
    public function readStream(Media $media, string $path, bool $conversion = false): mixed
    {
        return $this->diskFor($media, $conversion)->readStream($path);
    }

    /**
     * Write a stream to the file.
     *
     * The caller keeps ownership of the source stream.
     *
     * @throws RuntimeException When the value is not an open stream.
     */
    public function writeStream(Media $media, string $path, mixed $stream, bool $conversion = false): bool
    {
        throw_unless(is_resource($stream), RuntimeException::class, 'Expected a readable stream.');

        return $this->diskFor($media, $conversion)->writeStream($path, $stream);
    }

    /**
     * Copy a derivative file from one media location to another.
     *
     * Both paths resolve on the conversions disk of their media (the
     * original disk when no conversions disk is set).
     * Uses the native copy on the same disk and the native cross-disk copy
     * otherwise.
     *
     * @param  Media  $source  Media that owns the source file.
     * @param  string  $sourcePath  Source path on the source disk.
     * @param  Media  $target  Media that owns the target file.
     * @param  string  $targetPath  Target path on the target disk.
     * @return bool True when the file was copied.
     */
    public function copyDerivativeFile(Media $source, string $sourcePath, Media $target, string $targetPath): bool
    {
        $from = $this->diskFor($source, true);
        $to = $this->diskFor($target, true);

        if ($from === $to) {
            return $from->copy($sourcePath, $targetPath);
        }

        return $from->copyToDisk($to, $sourcePath, $targetPath);
    }
}
