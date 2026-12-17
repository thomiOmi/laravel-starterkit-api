<?php

declare(strict_types=1);

namespace Modules\Media\Support\Detection;

/**
 * Fast image dimension probing without a full decode.
 *
 * Uses getimagesize on the real file so oversized images are rejected
 * before the GD/Imagick pipeline allocates memory (decompression-bomb
 * protection). Returns null for non-images or unreadable files.
 */
final class ImageDimensions
{
    /**
     * Measured dimensions, oriented according to EXIF orientation.
     *
     * @return array{width: int, height: int}|null
     */
    public static function measure(string $realPath): ?array
    {
        $size = @getimagesize($realPath);

        if ($size === false) {
            return null;
        }

        $width = (int) $size[0];
        $height = (int) $size[1];
        $orientation = 1;

        if (function_exists('exif_read_data')) {
            $exif = @exif_read_data($realPath);
            $exifOrientation = is_array($exif) ? ($exif['Orientation'] ?? null) : null;
            $orientation = is_numeric($exifOrientation) ? (int) $exifOrientation : 1;
        }

        if ($orientation >= 5 && $orientation <= 8) {
            [$width, $height] = [$height, $width];
        }

        if ($width < 1 || $height < 1) {
            return null;
        }

        return ['width' => $width, 'height' => $height];
    }

    /**
     * Whether measured dimensions exceed any configured cap.
     *
     * @param  array{width: int, height: int}  $dimensions
     */
    public static function exceedsLimits(array $dimensions, int $maxWidth, int $maxHeight, int $maxPixels): bool
    {
        if ($dimensions['width'] > $maxWidth || $dimensions['height'] > $maxHeight) {
            return true;
        }

        return $maxPixels < $dimensions['width'] * $dimensions['height'];
    }
}
