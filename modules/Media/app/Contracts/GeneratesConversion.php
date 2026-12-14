<?php

declare(strict_types=1);

namespace Modules\Media\Contracts;

use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\Media\Conversions\ConversionGenerator;

/**
 * Contract for queued jobs that generate one named media conversion.
 *
 * Custom job classes configured through media.jobs.generate_conversion must
 * implement this interface and accept the same constructor arguments as the
 * default job (media id, conversion name), because the generator resolves
 * them from the container.
 */
interface GeneratesConversion extends ShouldQueue
{
    public function handle(ConversionGenerator $generator): void;
}
