<?php

declare(strict_types=1);

namespace Modules\Media\Tests\Feature\Support;

/**
 * Stream that accepts at most three bytes per write.
 */
final class PartialWriteStream
{
    /** @var list<string> */
    public static array $written = [];

    /** @var resource|null */
    public $context;

    public function stream_open(): bool
    {
        self::$written = [];

        return true;
    }

    public function stream_write(string $data): int
    {
        $chunk = substr($data, 0, 3);
        self::$written[] = $chunk;

        return strlen($chunk);
    }
}
