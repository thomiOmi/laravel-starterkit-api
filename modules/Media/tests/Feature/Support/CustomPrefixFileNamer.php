<?php

declare(strict_types=1);

namespace Modules\Media\Tests\Feature\Support;

use Modules\Media\Support\Conversions\Conversion;
use Modules\Media\Support\FileNamer\MediaFileNamer;

final class CustomPrefixFileNamer implements MediaFileNamer
{
    public function originalFileName(string $fileName): string
    {
        return 'custom-'.$fileName;
    }

    public function conversionFileName(string $fileName, Conversion $conversion): string
    {
        $name = pathinfo($fileName, PATHINFO_FILENAME);
        $extension = pathinfo($fileName, PATHINFO_EXTENSION);

        $converted = 'custom-'.$name.'-'.$conversion->name;

        return $extension !== '' ? $converted.'.'.$extension : $converted;
    }

    public function responsiveFileName(string $fileName, int $width): string
    {
        return $fileName;
    }
}
