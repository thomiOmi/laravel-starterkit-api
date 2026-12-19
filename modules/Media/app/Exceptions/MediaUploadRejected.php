<?php

declare(strict_types=1);

namespace Modules\Media\Exceptions;

use InvalidArgumentException;

/**
 * Thrown when an upload guard rejects the uploaded file.
 *
 * Extends InvalidArgumentException so programmatic callers keep the existing
 * contract, while the HTTP layer renders it as a 422 validation problem on
 * the file field instead of a generic 400 bad request.
 */
final class MediaUploadRejected extends InvalidArgumentException {}
