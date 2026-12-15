<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;
use Modules\Media\Support\Detection\AnimatedImage;

covers(AnimatedImage::class);

describe('AnimatedImage', function (): void {
    /**
     * Build a GIF whose first image descriptor is followed by more than the
     * old 64 KB prefix. The LZW payload is filler: detection only walks the
     * block structure.
     */
    function gifFrame(string $payload): string
    {
        $blocks = '';

        foreach (str_split($payload, 255) as $chunk) {
            $blocks .= chr(strlen($chunk)).$chunk;
        }

        return hex2bin('2c000000000100010000').chr(2).$blocks.chr(0);
    }

    function gifWithFirstFrameBytes(int $bytes): string
    {
        $header = hex2bin('47494638396101000100800000000000ffffff');

        return $header.gifFrame(str_repeat("\0", $bytes)).gifFrame("\x44\x01").hex2bin('3b');
    }

    function probeGif(string $bytes): bool
    {
        $path = tempnam(sys_get_temp_dir(), 'anim');
        throw_unless(is_string($path), RuntimeException::class, 'Temp file was not created.');

        try {
            file_put_contents($path, $bytes);

            return AnimatedImage::fromPath($path);
        } finally {
            File::delete($path);
        }
    }

    it('detects a two frame gif whose first frame exceeds 64 KB', function (): void {
        expect(probeGif(gifWithFirstFrameBytes(300 * 1024)))->toBeTrue();
    });

    it('detects a two frame gif whose first frame exceeds the old 2 MiB budget', function (): void {
        expect(probeGif(gifWithFirstFrameBytes(3 * 1024 * 1024)))->toBeTrue();
    });

    it('treats a large single frame gif as static', function (): void {
        $header = hex2bin('47494638396101000100800000000000ffffff');

        expect(probeGif($header.gifFrame(str_repeat("\0", 300 * 1024)).hex2bin('3b')))->toBeFalse();
    });

    it('treats a truncated two frame gif as static', function (): void {
        $bytes = gifWithFirstFrameBytes(300 * 1024);

        expect(probeGif(substr($bytes, 0, 100 * 1024)))->toBeFalse();
    });

    it('honours a lowered scan budget from config', function (): void {
        config()->set('media.limits.image.animated_scan_bytes', 64 * 1024);

        expect(probeGif(gifWithFirstFrameBytes(300 * 1024)))->toBeFalse();
    });
});
