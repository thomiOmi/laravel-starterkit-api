<?php

declare(strict_types=1);

namespace Modules\Media\Support\Conversions;

use Illuminate\Contracts\Image\Transformation;

/**
 * Marker transformation that strips embedded metadata from the image.
 *
 * The actual work is registered per driver in the media service provider:
 * Imagick carries EXIF and other profiles through re-encoding, while GD
 * drops them by itself.
 */
final class StripMetadata implements Transformation {}
