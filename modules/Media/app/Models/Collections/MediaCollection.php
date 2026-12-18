<?php

declare(strict_types=1);

namespace Modules\Media\Models\Collections;

use Illuminate\Database\Eloquent\Collection;
use Modules\Media\Models\Media;

/**
 * Collection of media models returned by the reader methods.
 *
 * A dedicated type keeps the public return type stable and leaves room for
 * media-specific helpers, mirroring the Spatie collection without depending
 * on the package.
 *
 * @extends Collection<int, Media>
 */
class MediaCollection extends Collection {}
