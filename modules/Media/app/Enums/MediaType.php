<?php

declare(strict_types=1);

namespace Modules\Media\Enums;

use Modules\Media\Support\Detection\FileTypeRegistry;

/**
 * Coarse classification derived from the MIME detected from file contents.
 *
 * The values are the strings exposed on the MediaResource `type` field. They
 * are intentionally broad: a starter kit needs to tell documents, video, and
 * audio apart without per-format processing.
 */
enum MediaType: string
{
    case Image = 'image';
    case Document = 'document';
    case Video = 'video';
    case Audio = 'audio';
    case Other = 'other';

    /**
     * Normalize a MIME string and map it to a coarse media type.
     *
     * Parameters such as `charset=utf-8` are ignored, and casing is not
     * significant. Unknown and empty values fall through to `Other` so that
     * the classification never invents a type for content it cannot name.
     */
    public static function fromMime(string $mime): self
    {
        $normalized = strtolower(trim(explode(';', $mime, 2)[0]));

        if (str_starts_with($normalized, 'image/')) {
            return self::Image;
        }

        if (str_starts_with($normalized, 'video/')) {
            return self::Video;
        }

        if (str_starts_with($normalized, 'audio/')) {
            return self::Audio;
        }

        if (in_array($normalized, FileTypeRegistry::DOCUMENT_MIMES, true)) {
            return self::Document;
        }

        return self::Other;
    }
}
