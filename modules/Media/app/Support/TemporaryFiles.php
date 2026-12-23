<?php

declare(strict_types=1);

namespace Modules\Media\Support;

use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Creates and removes per-operation temporary files on the local disk.
 *
 * A single owner for temp paths keeps naming (prefix + ULID) and cleanup
 * consistent across sources, copies, downloads, and conversions.
 */
final class TemporaryFiles
{
    private const string DIRECTORY = 'media-temp';

    /** Temporary files older than this are leftovers from a crashed process. */
    private const int MAX_AGE_SECONDS = 3600;

    /**
     * Create a unique temp file path on the local disk.
     *
     * The file itself is not created; callers write to the returned path.
     * Stale leftovers are pruned first so a crashed process cannot grow the
     * temp directory without bound.
     */
    public static function create(string $prefix): string
    {
        $disk = Storage::disk('local');
        $disk->makeDirectory(self::DIRECTORY);
        self::pruneStaleFiles($disk);

        return $disk->path(self::DIRECTORY.'/'.$prefix.'-'.Str::ulid());
    }

    /**
     * Copy a readable stream into the given path, closing only the destination.
     *
     * The caller keeps ownership of the source stream. With a byte cap, at
     * most cap plus one byte is copied so the caller can detect overflow.
     *
     * @return int Number of bytes copied.
     */
    public static function writeStream(mixed $stream, string $path, ?int $maxBytes = null): int
    {
        throw_unless(is_resource($stream), RuntimeException::class, 'Expected a readable stream.');

        $out = fopen($path, 'wb');

        throw_unless(is_resource($out), RuntimeException::class, 'Could not open the temporary file for writing.');

        try {
            $copied = stream_copy_to_stream($stream, $out, $maxBytes === null ? null : $maxBytes + 1);

            return is_int($copied) ? $copied : 0;
        } finally {
            fclose($out);
        }
    }

    /**
     * Copy a readable stream into a new temp file (the source stays open).
     */
    public static function fromStream(mixed $stream, string $prefix): string
    {
        $path = self::create($prefix);
        self::writeStream($stream, $path);

        return $path;
    }

    /**
     * Delete a temp file if it still exists.
     */
    public static function delete(string $path): void
    {
        if (is_file($path)) {
            File::delete($path);
        }
    }

    /**
     * Remove temporary files older than the retention window.
     *
     * Best effort: pruning is maintenance and must never fail an upload.
     */
    private static function pruneStaleFiles(Filesystem $disk): void
    {
        // At most one scan per hour across processes sharing the cache store;
        // a request that writes several temporary files pays for it once.
        if (! Cache::add('media:temporary-files:pruned', true, 3600)) {
            return;
        }

        $cutoff = time() - self::MAX_AGE_SECONDS;

        try {
            foreach ($disk->files(self::DIRECTORY) as $file) {
                if ($disk->lastModified($file) <= $cutoff) {
                    $disk->delete($file);
                }
            }
        } catch (Throwable) {
            // A failed prune only delays cleanup to the next run.
        }
    }
}
