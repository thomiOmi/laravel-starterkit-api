<?php

declare(strict_types=1);

namespace Modules\Media\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Media\Models\Media;
use Modules\Media\Support\Conversions\Conversion;

final readonly class ConversionHasBeenCompleted implements ShouldDispatchAfterCommit
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public Media $media,
        public Conversion $conversion,
        public bool $completed,
    ) {}
}
