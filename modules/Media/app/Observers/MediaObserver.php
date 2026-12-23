<?php

declare(strict_types=1);

namespace Modules\Media\Observers;

use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Support\Facades\Log;
use Modules\Media\Models\Media;
use Modules\Media\Support\FileRemover\MediaFilesSnapshot;
use Modules\Media\Support\MediaManager;
use Throwable;
use WeakMap;

/**
 * Keeps stored files in sync with media rows.
 *
 * Captures every storage target in "deleting" (before paths become
 * unreadable), then removes them in the after-commit "deleted" handler so a
 * rolled-back delete never loses files.
 */
final class MediaObserver implements ShouldHandleEventsAfterCommit
{
    /** @var WeakMap<Media, MediaFilesSnapshot> */
    private static WeakMap $snapshots;

    public function __construct()
    {
        self::$snapshots ??= new WeakMap;
    }

    /**
     * Capture storage targets before the row is removed.
     */
    public function deleting(Media $media): void
    {
        // The row's derivative bookkeeping is the source for these paths, so
        // it must be read before the DELETE runs.
        self::$snapshots[$media] = MediaFilesSnapshot::capture($media);
    }

    /**
     * Remove captured files after the row removal commits.
     */
    public function deleted(Media $media): void
    {
        $snapshot = self::$snapshots[$media] ?? null;

        if ($snapshot === null) {
            return;
        }

        unset(self::$snapshots[$media]);

        try {
            resolve(MediaManager::class)->fileRemover()->removeCapturedFiles($snapshot);
        } catch (Throwable $throwable) {
            Log::warning('Media file deletion failed.', [
                'media_id' => $snapshot->mediaId,
                'path'     => $snapshot->files[0]['path'] ?? '',
                'disk'     => $snapshot->files[0]['disk'] ?? '',
                'files'    => $snapshot->files,
                'error'    => $throwable->getMessage(),
            ]);
        }
    }
}
