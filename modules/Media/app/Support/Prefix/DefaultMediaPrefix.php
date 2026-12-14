<?php

declare(strict_types=1);

namespace Modules\Media\Support\Prefix;

use InvalidArgumentException;
use Override;

/**
 * Prefix strategy backed by the media.prefix configuration value.
 */
final readonly class DefaultMediaPrefix implements MediaPrefix
{
    #[Override]
    public function prefix(): string
    {
        return trim(config()->string('media.prefix', ''));
    }

    #[Override]
    public function join(string ...$segments): string
    {
        $parts = [];

        foreach ($segments as $segment) {
            $trimmed = trim(str_replace('\\', '/', $segment), '/');

            if ($trimmed === '') {
                continue;
            }

            throw_if($trimmed === '.' || $trimmed === '..' || str_contains($trimmed, '../'), InvalidArgumentException::class, 'Invalid storage path segment.');

            $parts[] = $trimmed;
        }

        $prefix = $this->prefix();

        if ($prefix !== '') {
            array_unshift($parts, trim($prefix, '/'));
        }

        return implode('/', $parts);
    }

    #[Override]
    public function basePath(string $collectionName, string $fileName): string
    {
        return $this->join($collectionName, $fileName);
    }

    #[Override]
    public function directory(string $collectionName): string
    {
        return $this->join($collectionName);
    }
}
