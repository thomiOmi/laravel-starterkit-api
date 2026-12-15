<?php

declare(strict_types=1);

namespace Modules\Media\Tests\Feature\Support;

use Modules\Media\Support\Conversions\Conversion;
use Modules\Media\Support\FileNamer\MediaFileNamer;

final class ConstantFileNamer implements MediaFileNamer
{
    public function originalFileName(string $fileName): string
    {
        return 'fixed.pdf';
    }

    public function conversionFileName(string $fileName, Conversion $conversion): string
    {
        return 'fixed-'.$conversion->name.'.pdf';
    }

    public function responsiveFileName(string $fileName, int $width): string
    {
        return $fileName;
    }
}
