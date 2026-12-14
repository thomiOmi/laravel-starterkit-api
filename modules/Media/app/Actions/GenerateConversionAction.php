<?php

declare(strict_types=1);

namespace Modules\Media\Actions;

use Modules\Media\Conversions\Conversion;
use Modules\Media\Models\Media;
use Modules\Media\Services\ConversionGenerator;

/**
 * Generate a single named conversion for a media item.
 */
final readonly class GenerateConversionAction
{
    public function __construct(
        private ConversionGenerator $generator,
    ) {}

    public function handle(Media $media, Conversion $conversion): bool
    {
        return $this->generator->generateOne($media, $conversion);
    }
}
