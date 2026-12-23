<?php

declare(strict_types=1);

namespace Modules\Media\Support\Placeholders;

use Illuminate\Support\Facades\Image;
use Override;
use Throwable;

/**
 * Dominant color of the image, usable as a solid CSS background while the
 * real image loads. Uses the first-party Illuminate\Image color extraction.
 */
final readonly class DominantColorPlaceholder implements TinyPlaceholderGenerator
{
    /**
     * Extract the dominant color as a placeholder.
     */
    #[Override]
    public function generate(string $sourcePath, string $sourceDisk): ?array
    {
        try {
            $color = Image::fromStorage($sourcePath, $sourceDisk)->dominantColor();

            return $color !== '' ? ['color' => $color] : null;
        } catch (Throwable) {
            return null;
        }
    }
}
