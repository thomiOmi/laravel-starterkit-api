<?php

declare(strict_types=1);

namespace Modules\Media\Support\Limits;

use Modules\Media\Enums\MediaType;

/**
 * Resolves the upload size limit for a detected MIME type.
 *
 * Per-type limits win over the global default, and values are expressed in
 * bytes. Shared by the HTTP validation rule and the programmatic upload guard
 * so both entry points enforce exactly the same policy.
 */
final class FileSizeLimit
{
    public static function forMime(string $mimeType): int
    {
        // Raw read: a malformed map (for example a string from env) is
        // ignored and falls back to the global limit instead of throwing.
        $byType = config('media.limits.max_file_size_by_type');
        $type = MediaType::fromMime($mimeType)->value;
        $configured = is_array($byType) ? ($byType[$type] ?? null) : null;

        if (is_numeric($configured) && (int) $configured > 0) {
            return (int) $configured;
        }

        return config()->integer('media.limits.max_file_size');
    }

    /**
     * Largest upload limit configured across every media type.
     *
     * Materialized sources are capped with this value before the per-type
     * guard runs, so a stream cannot fill the temporary disk ahead of
     * validation. The per-type guard still rejects the file afterwards.
     */
    public static function maxConfiguredBytes(): int
    {
        $max = config()->integer('media.limits.max_file_size');
        $byType = config('media.limits.max_file_size_by_type');

        if (is_array($byType)) {
            foreach ($byType as $configured) {
                if (is_numeric($configured) && (int) $configured > $max) {
                    $max = (int) $configured;
                }
            }
        }

        return max(1, $max);
    }
}
