<?php

declare(strict_types=1);

namespace Modules\Media\Support\Prefix;

/**
 * Builds storage paths under the optional media prefix.
 *
 * Reads and writes must agree: path generators, uploads, conversions, and
 * cleanup all build paths through this seam, so changing the prefix strategy
 * moves everything at once. External consumers resolve paths through the
 * Media model, never by importing this internal seam.
 */
interface MediaPrefix
{
    /**
     * The raw configured prefix, without surrounding slashes.
     */
    public function prefix(): string;

    /**
     * Join path segments under the prefix, rejecting traversal segments.
     */
    public function join(string ...$segments): string;

    /**
     * Storage path of an original file.
     */
    public function basePath(string $collectionName, string $fileName): string;

    /**
     * Storage directory of a collection.
     */
    public function directory(string $collectionName): string;
}
