<?php

declare(strict_types=1);

namespace Modules\Media\Tests\Feature\Support;

use Modules\Media\Contracts\ConversionDefinition;
use Modules\Media\Support\FileNamer\MediaFileNamer;

final class EvilPhpFileNamerFake implements MediaFileNamer
{
    public function originalFileName(string $fileName): string
    {
        return 'evil.php';
    }

    public function conversionFileName(string $fileName, ConversionDefinition $conversion): string
    {
        return 'evil-'.$conversion->name.'.php';
    }

    public function responsiveFileName(string $fileName, int $width): string
    {
        return $fileName;
    }
}
