<?php

declare(strict_types=1);

namespace Modules\Media\Support\Placeholders;

use Illuminate\Support\Facades\Image;
use Modules\Media\Support\Conversions\StripMetadata;
use Override;
use Throwable;

/**
 * Tiny blurred image encoded as a data URI.
 *
 * The width, quality, and output format come from the media.placeholder
 * config block; the result is typically a few hundred bytes.
 */
final readonly class BlurredPlaceholder implements TinyPlaceholderGenerator
{
    /** Generate a tiny blurred data-URI placeholder. */
    #[Override]
    public function generate(string $sourcePath, string $sourceDisk): ?array
    {
        try {
            $width = max(1, config()->integer('media.placeholder.width', 20));
            $quality = min(100, max(1, config()->integer('media.placeholder.quality', 60)));
            $format = config()->string('media.placeholder.format', 'webp');

            $image = Image::fromStorage($sourcePath, $sourceDisk);
            $targetWidth = max(1, min($width, $image->width()));

            $placeholder = $image
                ->scale(width: $targetWidth)
                ->blur(5)
                ->transform(new StripMetadata)
                ->toFormat($format)
                ->quality($quality)
                ->toDataUri();

            return ['placeholder' => $placeholder];
        } catch (Throwable) {
            return null;
        }
    }
}
