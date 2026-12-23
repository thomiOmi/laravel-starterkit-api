<?php

declare(strict_types=1);

namespace Modules\Media\Support\Prefix;

use InvalidArgumentException;
use Override;

/**
 * Prefix strategy backed by the media.storage.prefix configuration value.
 */
final readonly class DefaultMediaPrefix implements MediaPrefix
{
    /**
     * The configured prefix, trimmed, rejecting traversal segments.
     */
    #[Override]
    public function prefix(): string
    {
        $prefix = trim(str_replace('\\', '/', config()->string('media.storage.prefix', '')), '/');

        foreach (explode('/', $prefix) as $segment) {
            throw_if($segment === '.' || $segment === '..', InvalidArgumentException::class, 'Invalid storage prefix segment.');
        }

        return $prefix;
    }

    /**
     * Join segments under the prefix, rejecting traversal segments.
     */
    #[Override]
    public function join(string ...$segments): string
    {
        $parts = [];

        foreach ($segments as $segment) {
            $trimmed = trim(str_replace('\\', '/', $segment), '/');

            if ($trimmed === '') {
                continue;
            }

            foreach (explode('/', $trimmed) as $part) {
                throw_if($part === '.' || $part === '..', InvalidArgumentException::class, 'Invalid storage path segment.');
            }

            $parts[] = $trimmed;
        }

        $prefix = $this->prefix();

        if ($prefix !== '') {
            array_unshift($parts, trim($prefix, '/'));
        }

        return implode('/', $parts);
    }

    /**
     * Storage path of an original file.
     */
    #[Override]
    public function basePath(string $collectionName, string $fileName): string
    {
        return $this->join($collectionName, $fileName);
    }

    /**
     * Storage directory of a collection.
     */
    #[Override]
    public function directory(string $collectionName): string
    {
        return $this->join($collectionName);
    }
}
