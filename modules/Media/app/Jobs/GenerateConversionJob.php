<?php

declare(strict_types=1);

namespace Modules\Media\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Attributes\Backoff;
use Illuminate\Queue\Attributes\Timeout;
use Illuminate\Queue\Attributes\Tries;
use Illuminate\Support\Facades\Log;
use Modules\Media\Contracts\GeneratesConversion;
use Modules\Media\Events\MediaProcessingFailed;
use Modules\Media\Models\Media;
use Modules\Media\Services\ConversionService;
use Throwable;

/**
 * Generate one named conversion for a media item in the background.
 *
 * Deterministic generation failures are recorded as flags by the generator
 * and do not release the job for pointless retries; unexpected throwables
 * propagate so the queue retry policy applies.
 */
#[Backoff([10, 30])]
#[Timeout(60)]
#[Tries(3)]
final class GenerateConversionJob implements GeneratesConversion, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $mediaId,
        public readonly string $conversionName,
    ) {}

    /** Generate the configured conversion and refresh the aggregate media status. */
    public function handle(ConversionService $generator): void
    {
        $media = Media::query()->find($this->mediaId);

        if ($media === null) {
            Log::info('Media conversion skipped: media not found.', [
                'media_id' => $this->mediaId,
                'conversion' => $this->conversionName,
            ]);

            return;
        }

        $version = (string) $media->file_name;

        try {
            $media->markProcessing();
            $generator->generateNamed($media, $this->conversionName, $version);

            $fresh = $media->fresh();

            if (! $fresh instanceof Media || $fresh->file_name !== $version) {
                Log::info('Media conversion skipped: media was replaced.', [
                    'media_id' => $this->mediaId,
                    'conversion' => $this->conversionName,
                ]);

                return;
            }

            $definitions = $generator->definitionsFor($fresh);

            $generator->refreshStatus(
                $fresh,
                $generator->configuredNames($fresh, $definitions),
                awaitResponsive: $generator->responsiveTargetNames($fresh, $definitions) !== [],
                responsiveCompleted: false,
                started: true,
            );
        } catch (Throwable $throwable) {
            $media->markProcessingFailed($throwable->getMessage());
            event(new MediaProcessingFailed($media, $throwable->getMessage()));

            Log::error('Media conversion job failed.', [
                'media_id' => $this->mediaId,
                'conversion' => $this->conversionName,
                'error' => $throwable->getMessage(),
            ]);

            throw $throwable;
        }
    }
}
