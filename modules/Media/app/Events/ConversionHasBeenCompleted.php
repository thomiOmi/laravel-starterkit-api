<?php

declare(strict_types=1);

namespace Modules\Media\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Media\Contracts\ConversionDefinition;
use Modules\Media\Models\Media;

final readonly class ConversionHasBeenCompleted implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public Media $media,
        public ConversionDefinition $conversion,
        public bool $completed,
    ) {}
}
