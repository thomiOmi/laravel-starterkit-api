<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Modules\Media\Support\Scanners\ClamAvScanner;

covers(ClamAvScanner::class);

it('scans a clean file through a real clamav daemon', function (): void {
    if (getenv('MEDIA_CLAMAV_INTEGRATION') !== '1') {
        $this->markTestSkipped('Set MEDIA_CLAMAV_INTEGRATION=1 with a running clamd to run this check.');
    }

    $this->expectNotToPerformAssertions();

    $path = tempnam(sys_get_temp_dir(), 'clamav-integration-');
    throw_unless(is_string($path), RuntimeException::class, 'Could not create a temp file.');
    file_put_contents($path, 'hello world');

    try {
        (new ClamAvScanner)->scan($path);
    } finally {
        File::delete($path);
    }
});
