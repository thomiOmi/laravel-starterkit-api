<?php

declare(strict_types=1);

namespace Modules\Media\Events;

use Illuminate\Foundation\Events\Dispatchable;
use Illuminate\Queue\SerializesModels;
use Modules\Media\Contracts\ConversionDefinition;
use Modules\Media\Models\Media;

final readonly class ConversionWillStart
{
    use Dispatchable;
    use SerializesModels;

    public function __construct(
        public Media $media,
        public ConversionDefinition $conversion,
        public string $copiedOriginalFile,
    ) {}
}
