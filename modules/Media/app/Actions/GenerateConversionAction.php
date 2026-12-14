<?php

declare(strict_types=1);

namespace Modules\Media\Actions;

use Modules\Media\Models\Media;
use Modules\Media\Services\ConversionService;
use Modules\Media\Support\Conversions\Conversion;

/**
 * Generate a single named conversion for a media item.
 */
final readonly class GenerateConversionAction
{
    public function __construct(
        private ConversionService $generator,
    ) {}

    public function handle(Media $media, Conversion $conversion): bool
    {
        return $this->generator->generateOne($media, $conversion);
    }
}
