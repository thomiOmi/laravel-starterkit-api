<?php

declare(strict_types=1);

namespace Modules\Media\Support\Conversions\ImageGenerators;

use Modules\Media\Contracts\ConversionDefinition;
use Override;

/**
 * Hands the stored raster file to the image pipeline unchanged.
 *
 * Formats the active driver cannot decode are rejected up front, so a
 * conversion is never attempted against undecodable bytes.
 */
final readonly class RasterImageGenerator implements ImageGenerator
{
    /** @var array<int, string> */
    private const array UNDECODABLE_MIMES = ['image/heic', 'image/heif', 'image/svg+xml', 'image/tiff', 'image/psd', 'image/jp2', 'image/jxl', 'image/eps'];

    #[Override]
    public function supports(string $mimeType): bool
    {
        if (! str_starts_with($mimeType, 'image/')) {
            return false;
        }

        // Imagick's delegates decide decodability; a format this build cannot
        // read is recorded as a failed conversion flag by the engine.
        if (config()->string('images.default', 'gd') === 'imagick') {
            return true;
        }

        if (in_array($mimeType, self::UNDECODABLE_MIMES, true)) {
            return false;
        }

        return $mimeType !== 'image/avif' || (gd_info()['AVIF Support'] ?? false) === true;
    }

    #[Override]
    public function convert(string $sourcePath, ConversionDefinition $conversion): string
    {
        return $sourcePath;
    }
}
