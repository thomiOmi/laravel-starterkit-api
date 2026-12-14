<?php

declare(strict_types=1);

namespace Modules\Media\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Media\Models\Media;
use Modules\Media\Support\Conversions\Conversion;

final readonly class ConversionWillStart
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public Media $media,
        public Conversion $conversion,
        public string $copiedOriginalFile,
    ) {}
}
