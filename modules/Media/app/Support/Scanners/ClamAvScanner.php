<?php

declare(strict_types=1);

namespace Modules\Media\Support\Scanners;

use InvalidArgumentException;
use Override;
use RuntimeException;

/**
 * Malware scanner backed by a ClamAV daemon over TCP.
 *
 * Streams the file with the INSTREAM protocol so the bytes never leave the
 * machine running the daemon. A virus signature rejects the file, while an
 * unreachable or failing daemon raises a runtime error so the upload fails
 * closed instead of passing unscanned.
 */
final readonly class ClamAvScanner implements MediaScanner
{
    /** Bytes per INSTREAM chunk. ClamAV accepts up to its stream limit. */
    private const int CHUNK_BYTES = 8192;

    /**
     * @param string $host           ClamAV daemon host.
     * @param int    $port           ClamAV daemon TCP port.
     * @param int    $timeoutSeconds Connect and read timeout in seconds.
     */
    public function __construct(
        private string $host = '127.0.0.1',
        private int $port = 3310,
        private int $timeoutSeconds = 10,
    ) {}

    #[Override]
    public function scan(string $realPath): void
    {
        $timeout = max(1, $this->timeoutSeconds);

        $stream = @stream_socket_client("tcp://{$this->host}:{$this->port}", $errorCode, $errorMessage, $timeout);

        throw_unless(is_resource($stream), RuntimeException::class, "ClamAV daemon is unreachable at {$this->host}:{$this->port}.");

        stream_set_timeout($stream, $timeout);

        try {
            $this->send($stream, "zINSTREAM\0");

            foreach (self::streamChunks($realPath) as $chunk) {
                $this->send($stream, pack('N', strlen($chunk)).$chunk);
            }

            $this->send($stream, pack('N', 0));
            $response = stream_get_contents($stream);
        } finally {
            fclose($stream);
        }

        self::interpretResponse(is_string($response) ? $response : '');
    }

    /**
     * Read the file in bounded chunks for the INSTREAM protocol.
     *
     * An empty read at EOF ends the stream, but a failed read must abort the
     * scan: otherwise a truncated stream could still be answered with OK.
     *
     *
     * @throws RuntimeException When the file cannot be read.
     *
     * @return iterable<int, string>
     */
    public static function streamChunks(string $realPath): iterable
    {
        $handle = @fopen($realPath, 'rb');

        throw_unless(is_resource($handle), RuntimeException::class, 'The file could not be opened for scanning.');

        try {
            while (! feof($handle)) {
                $chunk = fread($handle, self::CHUNK_BYTES);

                throw_if($chunk === false, RuntimeException::class, 'The file could not be read while scanning.');

                if ($chunk === '') {
                    break;
                }

                yield $chunk;
            }
        } finally {
            fclose($handle);
        }
    }

    /**
     * Map a ClamAV response to an outcome.
     *
     * @throws InvalidArgumentException When a virus signature was found.
     * @throws RuntimeException         When the daemon did not complete the scan.
     */
    public static function interpretResponse(string $response): void
    {
        $trimmed = trim($response);

        if (str_contains($trimmed, 'FOUND')) {
            throw new InvalidArgumentException(__('validation.media_malware_detected'));
        }

        throw_unless(str_ends_with($trimmed, 'OK'), RuntimeException::class, 'ClamAV scan failed: '.($trimmed !== '' ? $trimmed : 'empty response'));
    }

    /**
     * Write the whole payload, retrying short writes.
     *
     * A stream may accept only part of the payload, so the remainder is
     * written again. A write that accepts nothing means the connection is
     * gone: retrying would never make progress.
     *
     * @param resource $stream
     */
    public static function writeAll(mixed $stream, string $payload): void
    {
        $offset = 0;
        $length = strlen($payload);

        while ($offset < $length) {
            $written = fwrite($stream, substr($payload, $offset));

            throw_if(! is_int($written) || $written === 0, RuntimeException::class, 'The ClamAV connection was lost while sending the file.');

            $offset += $written;
        }
    }

    /**
     * @param resource $stream
     */
    private function send(mixed $stream, string $payload): void
    {
        self::writeAll($stream, $payload);
    }
}
