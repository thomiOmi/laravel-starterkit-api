<?php

declare(strict_types=1);

namespace Modules\Media\Support\FileRemover;

use Modules\Media\Models\Media;

/**
 * Strategy for removing stored media files and derivative directories.
 *
 * Snapshots are captured while the row still exists, because paths cannot be
 * resolved after deletion. Swappable through media.storage.file_remover.
 */
interface MediaFileRemover
{
    /**
     * Remove all files relating to the media item.
     */
    public function removeAllFiles(Media $media): void;

    /**
     * Remove files from a snapshot captured before the media row was deleted.
     *
     * The observer captures the snapshot during `deleting` because the media
     * row, and with it every path resolved from it, is gone by the time an
     * after-commit callback can run.
     */
    public function removeCapturedFiles(MediaFilesSnapshot $snapshot): void;

    /**
     * Remove responsive files relating to the media item.
     */
    public function removeResponsiveImages(Media $media): void;

    /**
     * Remove a single file from the given disk.
     */
    public function removeFile(string $path, string $disk): void;
}
