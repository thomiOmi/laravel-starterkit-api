<?php

declare(strict_types=1);

namespace Modules\Media\Tests\Feature\Support;

/**
 * Stream that reads one chunk and then reports a read error.
 */
final class FailingReadStream
{
    /** @var resource|null */
    public $context;

    private int $reads = 0;

    public function stream_open(): bool
    {
        return true;
    }

    public function stream_read(): string|false
    {
        $this->reads++;

        return $this->reads > 1 ? false : str_repeat('a', 4);
    }

    public function stream_eof(): bool
    {
        return false;
    }
}
