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
        config(['media.scanner.clamav.port' => 1]);

        expect(function (): string {
            (new ClamAvScanner)->scan(__FILE__);

            return '';
        })->toThrow(RuntimeException::class, 'ClamAV daemon is unreachable');
    });
});
