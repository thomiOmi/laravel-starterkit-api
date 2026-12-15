<?php

declare(strict_types=1);

namespace Modules\Media\Actions;

use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Models\Media;
use Modules\Media\Services\ConversionService;
use Modules\Media\Support\Conversions\Conversion;

/**
 * Generate an on-demand conversion for the given media.
 *
 * The controller remains responsible for HTTP concerns (ETag,
 * If-None-Match, cache headers, derived-path derivation); this action
 * adapts the parsed modifier definition onto the shared conversion engine.
 */
final readonly class GenerateModifierConversionAction
{
    public function __construct(
        private ConversionService $generator,
    ) {}

    public function handle(Media $media, Conversion $conversion, string $conversionPath): bool
    {
        $sourcePath = $media->getPath();

        if (! is_string($sourcePath) || ! Storage::disk($media->disk)->exists($sourcePath)) {
            $mediaKey = $media->getKey();
            $notFoundKey = is_int($mediaKey) || is_string($mediaKey) ? $mediaKey : 0;

            throw (new ModelNotFoundException)->setModel(Media::class, $notFoundKey);
        }

        $disk = $media->conversions_disk ?? $media->disk;

        return $this->generator->generateToPath($media, $conversion, $conversionPath, $disk);
    }
}
