<?php

declare(strict_types=1);

namespace Modules\Media\Conversions\ImageGenerators;

use Modules\Media\Conversions\Conversion;
use Override;

final readonly class RasterImageGenerator implements ImageGenerator
{
    /** @var array<int, string> */
    private const array UNDECODABLE_MIMES = ['image/heic', 'image/heif', 'image/svg+xml', 'image/tiff', 'image/psd', 'image/jp2', 'image/jxl', 'image/eps'];

    #[Override]
    public function supports(string $mimeType): bool
    {
        if (! str_starts_with($mimeType, 'image/') || in_array($mimeType, self::UNDECODABLE_MIMES, true)) {
            return false;
        }

        return $mimeType !== 'image/avif' || (gd_info()['AVIF Support'] ?? false) === true;
    }

    #[Override]
    public function convert(string $sourcePath, Conversion $conversion): string
    {
        return $sourcePath;
    }
}
