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
use Modules\Media\Events\MediaProcessingFailed;
use Modules\Media\Models\Media;
use Modules\Media\Services\ConversionGenerator;
use RuntimeException;
use Throwable;

/**
 * Generate responsive image siblings for a media item in the background.
 */
#[Backoff([10, 30])]
#[Timeout(60)]
#[Tries(3)]
final class GenerateResponsiveImagesJob implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $mediaId,
    ) {}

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
            $path = $media->getPath();
            throw_if(! is_string($path) || ! Storage::disk($media->disk)->exists($path), RuntimeException::class, 'The source media file is missing.');

            $media->markProcessing();
            $responsive->handle($media);
            $generator->refreshStatus(
                $media,
                $generator->configuredNames($media),
                awaitResponsive: true,
                responsiveCompleted: true,
                started: true,
            );
        } catch (Throwable $throwable) {
            $media->markProcessingFailed($throwable->getMessage());
            event(new MediaProcessingFailed($media, $throwable->getMessage()));

            Log::error('Responsive image generation job failed.', [
                'media_id' => $this->mediaId,
                'error' => $throwable->getMessage(),
            ]);

            throw $throwable;
        }
    }
}
