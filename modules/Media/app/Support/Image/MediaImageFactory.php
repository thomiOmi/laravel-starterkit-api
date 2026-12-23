<?php

declare(strict_types=1);

namespace Modules\Media\Support\Image;

use Intervention\Image\Drivers\Gd\Driver as GdDriver;
use Intervention\Image\Drivers\Imagick\Driver as ImagickDriver;
use Intervention\Image\ImageManager;

/**
 * Builds the Intervention manager used by media image processing.
 *
 * The driver follows the application image driver and the configuration
 * always strips metadata, so conversions and responsive siblings share one
 * construction instead of repeating it.
 */
final class MediaImageFactory
{
    /**
     * Create the image manager for a media encode.
     *
     * @param bool $decodeAnimation Whether every animation frame should be decoded.
     */
    public static function make(bool $decodeAnimation = false): ImageManager
    {
        $config = MediaImageConfig::make($decodeAnimation);

        return new ImageManager(
            match (config()->string('images.default', 'gd')) {
                'imagick' => new ImagickDriver($config),
                default   => new GdDriver($config),
            },
        );
    }
}
