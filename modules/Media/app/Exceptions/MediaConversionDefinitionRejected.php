<?php

declare(strict_types=1);

namespace Modules\Media\Exceptions;

use RuntimeException;

/**
 * Thrown when a conversion definition cannot be run by the engine.
 *
 * The upload action catches this one so a stored upload survives a bad
 * custom definition, while unrelated configuration failures still surface.
 */
final class MediaConversionDefinitionRejected extends RuntimeException {}
