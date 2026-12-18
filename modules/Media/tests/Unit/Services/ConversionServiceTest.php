<?php

declare(strict_types=1);

use Modules\Media\Services\ConversionService;
use Modules\Media\Support\Conversions\ImageGenerators\RasterImageGenerator;

covers(ConversionService::class);

describe('ConversionService', function (): void {
    it('reports whether a configured generator supports a mime type', function (): void {
        config(['media.image_generators' => [RasterImageGenerator::class]]);

        $service = resolve(ConversionService::class);

        expect($service->supportsType('image/png'))->toBeTrue()
            ->and($service->supportsType('application/pdf'))->toBeFalse();
    });
});
