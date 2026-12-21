<?php

declare(strict_types=1);

it('ships the documented media defaults', function (): void {
    expect(config('media.storage.disk'))->toBe('public')
        ->and(config('media.storage.private_disk'))->toBe('local')
        ->and(config('media.storage.conversions_disk'))->toBeNull()
        ->and(config('media.limits.max_file_size'))->toBe(1024 * 1024 * 10)
        ->and(config('media.limits.image.max_pixels'))->toBe(16000000)
        ->and(config('media.queue.conversions_by_default'))->toBeTrue()
        ->and(config('media.queue.after_commit'))->toBeTrue()
        ->and(config('media.downloader'))->toHaveKeys(['driver', 'ssl', 'timeout', 'allow_http'])
        ->and(config('media.downloader.ssl', true))->toBeTrue()
        ->and(config('media.downloader.timeout', 10))->toBe(10)
        ->and(config('media.downloader.allow_http', false))->toBeFalse()
        ->and(config('media.scanner.enabled'))->toBeTrue()
        ->and(config('media.derived.max_files_per_media'))->toBe(20)
        ->and(config('media.responsive.widths'))->toBe([320, 640, 1024, 1600])
        ->and(config('media.urls.temporary_lifetime'))->toBe(10)
        ->and(config('media.placeholder.enabled'))->toBeFalse()
        ->and(config('media.limits.image.animated_scan_bytes', 0))
        ->toBeGreaterThanOrEqual(config('media.limits.max_file_size', 1024 * 1024 * 10));
});
