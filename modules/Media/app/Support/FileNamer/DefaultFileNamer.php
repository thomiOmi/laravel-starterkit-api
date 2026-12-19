<?php

declare(strict_types=1);

namespace Modules\Media\Support\FileNamer;

use Modules\Media\Contracts\ConversionDefinition;

/**
 * Names originals verbatim and makes every derivative name unique.
 *
 * Conversions append the conversion name and responsive siblings append the
 * target width, so two derivatives of the same media never share a path.
 */
final readonly class DefaultFileNamer implements MediaFileNamer
{
    public function originalFileName(string $fileName): string
    {
        return $fileName;
    }

    public function conversionFileName(string $fileName, ConversionDefinition $conversion): string
    {
        $name = pathinfo($fileName, PATHINFO_FILENAME);
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);

        $converted = $name.'-'.$conversion->name;

        return $extension !== '' ? $converted.'.'.$extension : $converted;
    }

    public function responsiveFileName(string $fileName, int $width): string
    {
        $name = pathinfo($fileName, PATHINFO_FILENAME);
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);

        $responsive = $name.'-'.$width;

        return $extension !== '' ? $responsive.'.'.$extension : $responsive;
    }
}
