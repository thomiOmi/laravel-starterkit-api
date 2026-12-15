<?php

declare(strict_types=1);

namespace Modules\Media\Support\Detection;

/**
 * Cheap, bounded detection of animated image containers.
 *
 * GIF blocks are walked on the stream so a large first frame cannot push the
 * second descriptor beyond a fixed read buffer. PNG and WebP only need a
 * bounded prefix. Ambiguous or truncated input is treated as non-animated.
 */
final readonly class AnimatedImage
{
    /** Prefix kept for PNG and WebP, where the markers sit near the start. */
    private const int PREFIX_BYTES = 65536;

    /**
     * Bounded walk budget for GIF/PNG/WebP structure scanning, in bytes.
     *
     * Read from media.limits.image.animated_scan_bytes. Keep it at least as large as the
     * image upload limit, otherwise an accepted animated file could be cut
     * short and classified as static.
     */
    private static function maxScanBytes(): int
    {
        $configured = config()->integer('media.limits.image.animated_scan_bytes', 10 * 1024 * 1024);

        return $configured > 0 ? $configured : 10 * 1024 * 1024;
    }

    public static function fromPath(string $path): bool
    {
        $stream = @fopen($path, 'rb');

        if ($stream === false) {
            return false;
        }

        try {
            return self::fromStream($stream);
        } finally {
            fclose($stream);
        }
    }

    /**
     * @param  resource  $stream
     */
    public static function fromStream(mixed $stream): bool
    {
        $signature = fread($stream, 6);

        if (! is_string($signature) || strlen($signature) !== 6) {
            return false;
        }

        if ($signature === 'GIF87a' || $signature === 'GIF89a') {
            return self::animatedGifStream($stream);
        }

        $rest = fread($stream, self::PREFIX_BYTES - 6);
        $data = $signature.(is_string($rest) ? $rest : '');

        if (str_starts_with($data, "\x89PNG\r\n\x1a\n")) {
            return self::animatedPng($data);
        }

        if (str_starts_with($data, 'RIFF') && substr($data, 8, 4) === 'WEBP') {
            return self::animatedWebp($data);
        }

        return false;
    }

    /**
     * @param  resource  $stream
     */
    private static function animatedGifStream(mixed $stream): bool
    {
        $header = fread($stream, 7);

        if (! is_string($header) || strlen($header) !== 7) {
            return false;
        }

        $packed = ord($header[4]);
        $position = 13 + (($packed & 0x80) === 0 ? 0 : 3 * (2 ** (($packed & 0x07) + 1)));

        if (fseek($stream, $position) !== 0) {
            return false;
        }

        $consumed = $position;
        $steps = 0;
        $frames = 0;
        $limit = self::maxScanBytes();

        while ($steps++ < $limit && $consumed < $limit) {
            $byte = fgetc($stream);

            if ($byte === false) {
                return false;
            }

            $consumed++;

            if ($byte === "\x3B") {
                return false;
            }

            if ($byte === "\x2C") {
                $frames++;

                if ($frames > 1) {
                    return true;
                }

                $descriptor = fread($stream, 9);

                if (! is_string($descriptor) || strlen($descriptor) !== 9) {
                    return false;
                }

                $consumed += 9;
                $local = ord($descriptor[8]);

                if (($local & 0x80) !== 0) {
                    $skip = 3 * (2 ** (($local & 0x07) + 1));

                    if (fseek($stream, $skip, SEEK_CUR) !== 0 || $consumed + $skip > $limit) {
                        return false;
                    }

                    $consumed += $skip;
                }

                if (fgetc($stream) === false) {
                    return false;
                }

                $consumed++;
            } elseif ($byte === "\x21") {
                if (fgetc($stream) === false) {
                    return false;
                }

                $consumed++;
            } else {
                return false;
            }

            if (! self::skipStreamBlocks($stream, $consumed, $steps, $limit)) {
                return false;
            }
        }

        return false;
    }

    /**
     * @param  resource  $stream
     */
    private static function skipStreamBlocks(mixed $stream, int &$consumed, int &$steps, int $limit): bool
    {
        while ($steps++ < $limit && $consumed < $limit) {
            $sizeByte = fgetc($stream);

            if ($sizeByte === false) {
                return false;
            }

            $consumed++;
            $size = ord($sizeByte);

            if ($size === 0) {
                return true;
            }

            if ($consumed + $size > $limit || fseek($stream, $size, SEEK_CUR) !== 0) {
                return false;
            }

            $consumed += $size;
        }

        return false;
    }

    private static function animatedPng(string $data): bool
    {
        $length = strlen($data);
        $position = 8;
        $limit = self::maxScanBytes();

        for ($steps = 0; $steps < $limit && $position + 8 <= $length; $steps++) {
            $unpacked = unpack('N', substr($data, $position, 4));
            $chunkLength = is_array($unpacked) ? ($unpacked[1] ?? null) : null;

            if (! is_int($chunkLength)) {
                return false;
            }

            $type = substr($data, $position + 4, 4);

            if ($type === 'acTL') {
                return true;
            }

            if ($type === 'IDAT') {
                return false;
            }

            $next = $position + 12 + $chunkLength;

            if ($next <= $position || $next > $length) {
                return false;
            }

            $position = $next;
        }

        return false;
    }

    private static function animatedWebp(string $data): bool
    {
        $length = strlen($data);
        $position = 12;
        $limit = self::maxScanBytes();

        for ($steps = 0; $steps < $limit && $position + 8 <= $length; $steps++) {
            if (substr($data, $position, 4) === 'ANIM') {
                return true;
            }

            $unpacked = unpack('V', substr($data, $position + 4, 4));
            $chunkSize = is_array($unpacked) ? ($unpacked[1] ?? null) : null;

            if (! is_int($chunkSize)) {
                return false;
            }

            $next = $position + 8 + $chunkSize + ($chunkSize % 2);

            if ($next <= $position || $next > $length) {
                return false;
            }

            $position = $next;
        }

        return false;
    }
}
