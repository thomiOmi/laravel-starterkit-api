<?php

declare(strict_types=1);

namespace Modules\Media\Tests\Feature\Support;

use Modules\Media\Models\Media;

final class RecordingMediaObserver
{
    /** @var list<string> */
    public static array $deletedIds = [];

    public function deleted(Media $media): void
    {
        self::$deletedIds[] = (string) $media->id;
    }
}
