<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Modules\Media\Support\Scanners\ClamAvScanner;

covers(ClamAvScanner::class);

describe('ClamAV scanner protocol', function (): void {
    it('reads a file in bounded chunks', function (): void {
        $path = tempnam(sys_get_temp_dir(), 'clamav-chunks-');
        throw_unless(is_string($path), RuntimeException::class, 'Could not create a temp file.');
        file_put_contents($path, str_repeat('a', 20000));

        try {
            $chunks = iterator_to_array(ClamAvScanner::streamChunks($path), false);
        } finally {
            File::delete($path);
        }

        expect(array_map(strlen(...), $chunks))->toBe([8192, 8192, 3616]);
    });

    it('fails when the file cannot be opened', function (): void {
        expect(fn (): array => iterator_to_array(ClamAvScanner::streamChunks(sys_get_temp_dir().'/missing-'.uniqid()), false))
            ->toThrow(RuntimeException::class);
    });

    it('accepts a clean scan', function (): void {
        $this->expectNotToPerformAssertions();

        ClamAvScanner::interpretResponse("stream: OK\0");
    });

    it('rejects a virus signature', function (): void {
        expect(function (): string {
            ClamAvScanner::interpretResponse("stream: Win.Test.EICAR_HDB-1 FOUND\0");

            return '';
        })->toThrow(InvalidArgumentException::class, __('validation.media_malware_detected'));
    });

    it('fails closed on daemon errors', function (string $response): void {
        expect(function () use ($response): string {
            ClamAvScanner::interpretResponse($response);

            return '';
        })->toThrow(RuntimeException::class);
    })->with([
        'size limit' => ['INSTREAM size limit exceeded. ERROR'],
        'empty response' => [''],
    ]);

    it('fails closed when the daemon is unreachable', function (): void {
        expect(function (): string {
            new ClamAvScanner(port: 1)->scan(__FILE__);

            return '';
        })->toThrow(RuntimeException::class, 'ClamAV daemon is unreachable');
    });

    it('fails when the file cannot be read while streaming', function (): void {
        registerClamAvStreamWrapper('clamavfailingread', FailingReadStream::class);

        expect(fn (): array => iterator_to_array(ClamAvScanner::streamChunks('clamavfailingread://source'), false))
            ->toThrow(RuntimeException::class, 'The file could not be read while scanning.');
    });

    it('writes the whole payload when the stream accepts it partially', function (): void {
        registerClamAvStreamWrapper('clamavpartialwrite', PartialWriteStream::class);
        $stream = fopen('clamavpartialwrite://daemon', 'wb');
        throw_unless(is_resource($stream), RuntimeException::class, 'Could not open the wrapper stream.');

        try {
            ClamAvScanner::writeAll($stream, 'abcdefgh');
        } finally {
            fclose($stream);
        }

        expect(PartialWriteStream::$written)->toBe(['abc', 'def', 'gh']);
    });

    it('fails when the stream accepts no more bytes', function (): void {
        registerClamAvStreamWrapper('clamavstalledwrite', StalledWriteStream::class);
        $stream = fopen('clamavstalledwrite://daemon', 'wb');
        throw_unless(is_resource($stream), RuntimeException::class, 'Could not open the wrapper stream.');

        try {
            expect(fn (): mixed => ClamAvScanner::writeAll($stream, 'payload'))
                ->toThrow(RuntimeException::class, 'The ClamAV connection was lost while sending the file.');
        } finally {
            fclose($stream);
        }
    });
});

/**
 * Register a test stream wrapper once per process.
 *
 * @param  class-string  $wrapper
 */
function registerClamAvStreamWrapper(string $scheme, string $wrapper): void
{
    if (! in_array($scheme, stream_get_wrappers(), true)) {
        stream_wrapper_register($scheme, $wrapper);
    }
}

/** Stream that reads one chunk and then reports a read error. */
final class FailingReadStream
{
    /** @var resource|null */
    public $context;

    private int $reads = 0;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_read(int $count): string|false
    {
        $this->reads++;

        return $this->reads > 1 ? false : str_repeat('a', 4);
    }

    public function stream_eof(): bool
    {
        return false;
    }

    public function stream_close(): void {}
}

/** Stream that accepts at most three bytes per write. */
final class PartialWriteStream
{
    /** @var list<string> */
    public static array $written = [];

    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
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

    public function stream_close(): void {}
}

/** Stream that accepts no bytes at all. */
final class StalledWriteStream
{
    /** @var resource|null */
    public $context;

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        return true;
    }

    public function stream_write(string $data): int
    {
        return 0;
    }

    public function stream_close(): void {}
}
