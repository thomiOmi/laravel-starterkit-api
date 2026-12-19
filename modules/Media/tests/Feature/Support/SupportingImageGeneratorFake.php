<?php

declare(strict_types=1);

namespace Modules\Media\Tests\Feature\Support;

use Modules\Media\Contracts\ConversionDefinition;
use Modules\Media\Support\Conversions\ImageGenerators\ImageGenerator;

/**
 * Image generator double that supports a fixed set of mime types.
 */
final readonly class SupportingImageGeneratorFake implements ImageGenerator
{
    /**
     * @param  list<string>  $mimeTypes
     */
    public function __construct(private array $mimeTypes = ['image/heic']) {}

    public function supports(string $mimeType): bool
    {
        return in_array($mimeType, $this->mimeTypes, true);
    }

    public function convert(string $sourcePath, ConversionDefinition $conversion): string
    {
        return $sourcePath;
    }
}
