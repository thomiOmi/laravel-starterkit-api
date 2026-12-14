<?php

declare(strict_types=1);

namespace Modules\Media\Support\PathGenerator;

use Modules\Media\Models\Media;

/**
 * Owns every storage directory used by a media item.
 *
 * Swappable globally or per model through media.storage.path_generator and
 * media.storage.custom_path_generators.
 */
interface MediaPathGenerator
{
    /**
     * Original file path.
     */
    public function getPath(Media $media): string;

    /**
     * Directory for eager named conversions.
     */
    public function getPathForConversions(Media $media): string;

    /**
     * Directory for the on-demand derived conversion cache.
     */
    public function getPathForDerivedConversions(Media $media): string;

    /**
     * Directory for responsive image siblings.
     */
    public function getPathForResponsiveImages(Media $media): string;
}
