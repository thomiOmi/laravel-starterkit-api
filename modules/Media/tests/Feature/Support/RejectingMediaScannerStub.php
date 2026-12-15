<?php

declare(strict_types=1);

namespace Modules\Media\Tests\Feature\Support;

use InvalidArgumentException;
use Modules\Media\Support\Scanners\MediaScanner;

final class RejectingMediaScannerStub implements MediaScanner
{
    public function scan(string $realPath): void
    {
        throw new InvalidArgumentException(__('validation.media_malware_detected'));
    }
}
