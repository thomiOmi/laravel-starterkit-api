<?php

declare(strict_types=1);

namespace Modules\Media\Actions;

use InvalidArgumentException;
use Modules\Media\Conversions\ConversionGenerator;
use Modules\Media\Models\Media;
use RuntimeException;
use Throwable;

/**
 * Re-generate conversions for a media item, either synchronously or queued.
 */
final readonly class ReprocessMediaAction
{
    public function __construct(
        private ConversionGenerator $conversionService,
    ) {}

    public function handle(Media $media, bool $queued = false, ?string $conversion = null): void
    {
        if ($conversion !== null && $conversion !== '') {
            $media->markProcessing();

            try {
                $generated = $this->conversionService->generateNamed($media, $conversion);
            } catch (Throwable $exception) {
                $media->markProcessingFailed($exception->getMessage());

                throw $exception;
            }

            if ($generated === null) {
                $exception = new InvalidArgumentException("Conversion [{$conversion}] is not defined for this media.");
                $media->markProcessingFailed($exception->getMessage());

                throw $exception;
            }

            if ($generated === false) {
                $exception = new RuntimeException("Conversion [{$conversion}] failed to generate.");
                $media->markProcessingFailed($exception->getMessage());

                throw $exception;
            }

            $media->markProcessed();

            return;
        }

        if ($queued || config()->boolean('media.queue_conversions_by_default', true)) {
            $this->conversionService->dispatch($media, forceQueued: $queued ?: null);

            return;
        }

        $this->conversionService->dispatch($media, forceQueued: false);
    }
}
