<?php

declare(strict_types=1);

namespace Modules\Media\Support\Image;

use Intervention\Image\Config;

/**
 * Single source of truth for the Intervention configuration used by media encodes.
 *
 * Every path that encodes media images must strip embedded metadata, so the
 * strip flag lives here instead of being repeated at each call site.
 */
final class MediaImageConfig
{
    /**
     * Build the Intervention configuration for a media encode.
     *
     * @param  bool  $decodeAnimation  Whether every animation frame should be decoded.
     */
    public static function make(bool $decodeAnimation = true): Config
    {
        return new Config(decodeAnimation: $decodeAnimation, strip: true);
    }
}
