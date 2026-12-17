<?php

declare(strict_types=1);

namespace Modules\Media\Support\Image;

use Illuminate\Image\Drivers\ImagickDriver;
use Intervention\Image\Config;
use Intervention\Image\Drivers\Imagick\Driver as InterventionImagickDriver;
use Intervention\Image\ImageManager;

/**
 * Imagick driver that strips embedded metadata on every encode.
 *
 * Registered through the framework's image manager extension point, so all
 * encodes that go through the Image facade drop EXIF and other profiles
 * without each pipeline remembering to ask for it. ICC profiles are
 * preserved by Intervention's strip modifier.
 */
final class MediaImagickDriver extends ImagickDriver
{
    protected function createManager(): ImageManager
    {
        return new ImageManager(new InterventionImagickDriver(new Config(strip: true)));
    }
}
