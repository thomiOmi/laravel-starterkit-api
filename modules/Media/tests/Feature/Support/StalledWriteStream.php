<?php

declare(strict_types=1);

namespace Modules\Media\Tests\Feature\Support;

/**
 * Stream that accepts no bytes at all.
 */
final class StalledWriteStream
{
    /** @var resource|null */
    public $context;

    public function stream_open(): bool
    {
        return true;
    }

    public function stream_write(): int
    {
        return 0;
    }
}
