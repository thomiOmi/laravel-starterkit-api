<?php

declare(strict_types=1);

namespace Modules\Media\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Actions\GenerateResponsiveImagesAction;
use Modules\Media\Contracts\GeneratesResponsiveImages;
use Modules\Media\Conversions\ConversionGenerator;
use Modules\Media\Events\MediaProcessingFailed;
use Modules\Media\Models\Media;
use RuntimeException;
use Throwable;

/**
 * Generate responsive image siblings for a media item in the background.
 *
 * With no conversion name the siblings are generated from the original
 * file; with one, they are generated from that conversion's file.
 */
#[Backoff([10, 30])]
#[Timeout(60)]
#[Tries(3)]
final class GenerateResponsiveImagesJob implements GeneratesResponsiveImages, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $mediaId,
        public readonly ?string $conversionName = null,
    ) {}

    /** Generate responsive siblings for the target and refresh the aggregate media status. */
    public function handle(GenerateResponsiveImagesAction $responsive, ConversionGenerator $generator): void
    {
        $media = Media::query()->find($this->mediaId);

        if ($media === null) {
            Log::info('Responsive image generation skipped: media not found.', [
                'media_id' => $this->mediaId,
            ]);

            return;
        }

        try {
            $conversion = null;

            if ($this->conversionName !== null) {
                $definitions = $generator->definitionsFor($media);
                $conversion = $definitions[$this->conversionName] ?? null;

                if ($conversion === null) {
                    Log::warning('Responsive image generation skipped: conversion not defined.', [
                        'media_id' => $this->mediaId,
                        'conversion' => $this->conversionName,
                    ]);
                    $generator->refreshStatus($media, $generator->configuredNames($media), awaitResponsive: true, responsiveCompleted: true, started: true);

                    return;
                }
            }

            $path = $conversion !== null ? $media->conversionPath($conversion->name) : $media->getPath();
            $disk = $conversion !== null ? ($media->conversions_disk ?? $media->disk) : $media->disk;
            throw_if(! is_string($path) || ! Storage::disk($disk)->exists($path), RuntimeException::class, 'The source media file is missing.');

            $media->markProcessing();
            $responsive->handle($media, $conversion);
            $generator->refreshStatus($media, $generator->configuredNames($media), awaitResponsive: true, responsiveCompleted: true, started: true);
        } catch (Throwable $throwable) {
            $media->markProcessingFailed($throwable->getMessage());
            event(new MediaProcessingFailed($media, $throwable->getMessage()));

            Log::error('Responsive image generation job failed.', [
                'media_id' => $this->mediaId,
                'conversion' => $this->conversionName,
                'error' => $throwable->getMessage(),
            ]);

            throw $throwable;
        }
    }
}
