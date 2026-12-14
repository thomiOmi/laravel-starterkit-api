<?php

declare(strict_types=1);

namespace Modules\Media\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Creates and removes per-operation temporary files on the local disk.
 *
 * A single owner for temp paths keeps naming (prefix + ULID) and cleanup
 * consistent across sources, copies, downloads, and conversions.
 */
final class TemporaryFiles
{
    private const string DIRECTORY = 'media-temp';

    /**
     * Create a unique temp file path on the local disk.
     *
     * The file itself is not created; callers write to the returned path.
     */
    public static function create(string $prefix): string
    {
        Storage::disk('local')->makeDirectory(self::DIRECTORY);

        return Storage::disk('local')->path(self::DIRECTORY.'/'.$prefix.'-'.Str::ulid());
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
}
