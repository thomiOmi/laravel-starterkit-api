<?php

declare(strict_types=1);

namespace Modules\Media\Support\PathGenerator;

use Modules\Media\Models\Media;
use Modules\Media\Support\Prefix\MediaPrefix;

/**
 * Collection-scoped originals with id-scoped conversion directories.
 *
 * Originals (and their responsive siblings) live under
 * {prefix}/{collection_name}, while eager conversions and the derived cache
 * are addressed from the media id, so moving a media between collections
 * never strands its derivatives.
 */
final readonly class DefaultPathGenerator implements MediaPathGenerator
{
    public function __construct(
        private MediaPrefix $prefix,
    ) {}

    public function getPath(Media $media): string
    {
        return $this->prefix->basePath($media->collection_name, $media->file_name);
    }

    public function getPathForConversions(Media $media): string
    {
        return $this->prefix->join('conversions', (string) $media->id);
    }

    public function getPathForDerivedConversions(Media $media): string
    {
        return $this->prefix->join('conversions/derived', (string) $media->id);
    }

    public function getPathForResponsiveImages(Media $media): string
    {
        return dirname($this->getPath($media)).'/responsive-images';
    }
}
