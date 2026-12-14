<?php

declare(strict_types=1);

namespace Modules\Media\Support\FileNamer;

use Modules\Media\Conversions\Conversion;

interface MediaFileNamer
{
    public function originalFileName(string $fileName): string;

    public function conversionFileName(string $fileName, Conversion $conversion): string;

    public function responsiveFileName(string $fileName): string;
}
