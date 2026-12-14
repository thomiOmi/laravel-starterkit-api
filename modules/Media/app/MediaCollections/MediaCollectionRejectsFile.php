<?php

declare(strict_types=1);

namespace Modules\Media\MediaCollections;

use InvalidArgumentException;

/**
 * Thrown when a media collection refuses a file.
 *
 * Extends InvalidArgumentException so programmatic callers keep the existing
 * contract, while the HTTP layer renders it as a 422 validation problem.
 */
final class MediaCollectionRejectsFile extends InvalidArgumentException {}
