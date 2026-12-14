<?php

declare(strict_types=1);

namespace Modules\Media\Tests\Feature\Support;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Modules\Media\Contracts\GeneratesConversion;
use Modules\Media\Conversions\ConversionGenerator;

final class CustomGenerateConversionJob implements GeneratesConversion, ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $mediaId,
        public readonly string $conversionName,
    ) {}

    public function handle(ConversionGenerator $generator): void
    {
        // Marker job: the test only asserts that config-selected jobs dispatch.
    }
}
