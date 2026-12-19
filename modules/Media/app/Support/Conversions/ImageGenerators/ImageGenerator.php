<?php

declare(strict_types=1);

namespace Modules\Media\Support\Conversions\ImageGenerators;

use Modules\Media\Contracts\ConversionDefinition;

/**
 * Extracts a decodable still image from a media file for conversion.
 *
 * Only the raster generator is implemented in the current scope; generators
 * for PDF, SVG, and video plug in here later without changing the engine.
 */
interface ImageGenerator
{
    public function supports(string $mimeType): bool;

    /**
     * Return the local path the engine should decode for this conversion.
     */
    public function convert(string $sourcePath, ConversionDefinition $conversion): string;
}
