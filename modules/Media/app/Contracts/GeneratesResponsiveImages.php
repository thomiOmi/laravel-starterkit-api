<?php

declare(strict_types=1);

namespace Modules\Media\Contracts;

use Illuminate\Contracts\Queue\ShouldQueue;
use Modules\Media\Actions\GenerateResponsiveImagesAction;
use Modules\Media\Conversions\ConversionGenerator;

/**
 * Contract for queued jobs that generate responsive image siblings.
 *
 * Custom job classes configured through media.jobs.generate_responsive_images
 * must implement this interface and accept the same constructor arguments as
 * the default job (media id, optional conversion name), because the generator
 * resolves them from the container.
 */
interface GeneratesResponsiveImages extends ShouldQueue
{
    public function handle(GenerateResponsiveImagesAction $responsive, ConversionGenerator $generator): void;
}
