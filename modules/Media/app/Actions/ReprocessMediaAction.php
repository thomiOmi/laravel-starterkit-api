<?php

declare(strict_types=1);

namespace Modules\Media\Actions;

use InvalidArgumentException;
use Modules\Media\Models\Media;
use Modules\Media\Services\ConversionService;
use RuntimeException;

/**
 * Re-generate conversions for a media item, either synchronously or queued.
 */
final readonly class ReprocessMediaAction
{
    public function __construct(
        private ConversionService $conversionService,
    ) {}

    public function handle(Media $media, bool $queued = false, ?string $conversion = null): void
    {
        if ($conversion !== null && $conversion !== '') {
            $generated = $this->conversionService->generateNamed($media, $conversion);

            throw_if($generated === null, InvalidArgumentException::class, "Conversion [{$conversion}] is not defined for this media.");

            throw_if($generated === false, RuntimeException::class, "Conversion [{$conversion}] failed to generate.");

            return;
        }

        if ($queued || config()->boolean('media.queue.conversions_by_default', true)) {
            $this->conversionService->dispatch($media, forceQueued: $queued ?: null);

            return;
        }

        $this->conversionService->dispatch($media, forceQueued: false);
    }
}
