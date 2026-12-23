<?php

declare(strict_types=1);

namespace Modules\Media\Support\FileNamer;

use Modules\Media\Contracts\ConversionDefinition;

/**
 * Strategy for naming stored media files.
 *
 * Original, conversion, and responsive names are separate so a namer can
 * apply different rules per kind. Swappable through media.storage.file_namer.
 */
interface MediaFileNamer
{
    /**
     * Name the stored original file.
     */
    public function originalFileName(string $fileName): string;

    /**
     * Name a generated conversion file.
     */
    public function conversionFileName(string $fileName, ConversionDefinition $conversion): string;

    /**
     * Name a responsive sibling file for the given width.
     */
    public function responsiveFileName(string $fileName, int $width): string;
}
