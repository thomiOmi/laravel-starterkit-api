<?php

declare(strict_types=1);

namespace Modules\Media\Support\Image;

use Illuminate\Image\Drivers\GdDriver;
use Intervention\Image\Config;
use Intervention\Image\Drivers\Gd\Driver as InterventionGdDriver;
use Intervention\Image\ImageManager;

/**
 * GD driver that keeps the media encode configuration uniform.
 *
 * GD drops metadata while encoding, so the strip option has no visible
 * effect, but registering the same driver shape keeps the pipeline
 * identical across drivers.
 */
final class MediaGdDriver extends GdDriver
{
    protected function createManager(): ImageManager
    {
        return new ImageManager(new InterventionGdDriver(new Config(strip: true)));
    }
}
