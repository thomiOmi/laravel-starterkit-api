<?php

declare(strict_types=1);

namespace Modules\Media\Support;

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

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
     * Copy a readable stream into the given path, closing only the destination.
     *
     * The caller keeps ownership of the source stream.
     */
    public static function writeStream(mixed $stream, string $path): void
    {
        throw_unless(is_resource($stream), RuntimeException::class, 'Expected a readable stream.');

        $out = fopen($path, 'wb');

        throw_unless(is_resource($out), RuntimeException::class, 'Could not open the temporary file for writing.');

        try {
            stream_copy_to_stream($stream, $out);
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
}
