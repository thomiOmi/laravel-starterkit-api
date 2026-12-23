<?php

declare(strict_types=1);

namespace Modules\Media\Rules;

use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Http\UploadedFile;
use Modules\Media\Support\Detection\ImageDimensions;
use Modules\Media\Support\Detection\MediaMimeType;

/**
 * Rejects images whose total pixel count exceeds the configured maximum.
 *
 * Width and height caps are covered by Laravel's dimensions rule in the
 * request; this rule adds the pixel-count cap that protects against
 * decompression bombs regardless of image shape. Probing uses getimagesize
 * (no full decode) and non-images always pass; the mime rules own those.
 */
final class MaxImagePixelCount implements ValidationRule
{
    /**
     * Reject images above the configured pixel count.
     */
    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        if (! $value instanceof UploadedFile) {
            return;
        }

        $realPath = $value->getRealPath();

        if (! is_string($realPath) || $realPath === '') {
            return;
        }

        $detected = MediaMimeType::detect($realPath);

        if ($detected === null || ! MediaMimeType::isImage($detected)) {
            return;
        }

        $dimensions = ImageDimensions::measure($realPath);
        $maxPixels = config()->integer('media.limits.image.max_pixels', 25000000);

        if ($dimensions !== null && $maxPixels < $dimensions['width'] * $dimensions['height']) {
            $fail(__('validation.media_dimensions_exceeded'));
        }
    }
}
