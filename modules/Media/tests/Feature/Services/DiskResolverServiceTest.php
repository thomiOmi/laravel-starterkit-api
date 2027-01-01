<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Log;
use Modules\Media\Services\DiskResolverService;

covers(DiskResolverService::class);

it('logs an actionable warning when an S3 disk cannot be resolved', function (): void {
    $warnings = [];

    Log::shouldReceive('warning')
        ->once()
        ->andReturnUsing(function (string $message, array $context) use (&$warnings): void {
            $warnings[] = ['message' => $message, 'context' => $context];
        });

    config()->set('filesystems.disks.probe-s3', ['driver' => 's3']);

    $resolver = resolve(DiskResolverService::class);
    $diskResolves = new ReflectionMethod($resolver, 'diskResolves');

    expect($diskResolves->invoke($resolver, 'probe-s3'))->toBeFalse()
        ->and($warnings)->toHaveCount(1)
        ->and($warnings[0]['message'])->toContain('league/flysystem-aws-s3-v3')
        ->and($warnings[0]['context']['disk'])->toBe('probe-s3');
});
