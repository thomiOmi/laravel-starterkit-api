<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Validator;
use Modules\Media\Rules\MaxFileSizeByType;

covers(MaxFileSizeByType::class);

/**
 * Build an uploaded file whose content sniffing yields the given MIME prefix.
 */
function maxSizeByTypeUpload(string $name, string $header, int $kilobytes): UploadedFile
{
    $content = $header.str_repeat('x', max(0, ($kilobytes * 1024) - strlen($header)));

    return UploadedFile::fake()->createWithContent($name, $content);
}

/**
 * @return list<string>
 */
function maxSizeByTypeFailures(UploadedFile $file): array
{
    $messages = Validator::make(['file' => $file], ['file' => [new MaxFileSizeByType]])
        ->errors()
        ->get('file');

    $failures = [];

    foreach ($messages as $message) {
        if (is_array($message)) {
            foreach ($message as $nested) {
                $failures[] = $nested;
            }

            continue;
        }

        $failures[] = $message;
    }

    return $failures;
}

it('ships the approved per-type defaults in bytes', function (): void {
    expect(config('media.limits.max_file_size_by_type'))->toBe([
        'document' => 10 * 1024 * 1024,
        'audio'    => 20 * 1024 * 1024,
        'video'    => 50 * 1024 * 1024,
    ])
        ->and(config('media.limits.max_file_size'))->toBe(1024 * 1024 * 10);
});

describe('MaxFileSizeByType', function (): void {
    beforeEach(function (): void {
        config()->set('media.limits.max_file_size', 2048 * 1024);
        config()->set('media.limits.max_file_size_by_type', [
            'image'    => 2048 * 1024,
            'document' => 10240 * 1024,
            'audio'    => 20480 * 1024,
            'video'    => 51200 * 1024,
        ]);
    });

    it('uses the per-type limit instead of the global default', function (): void {
        $file = maxSizeByTypeUpload('clip.mp4', "\x00\x00\x00\x18ftypisom\x00\x00\x02\x00isomiso2", 3000);

        expect(maxSizeByTypeFailures($file))->toBeEmpty();
    });

    it('falls back to the global limit for a type without an entry', function (): void {
        $file = maxSizeByTypeUpload('bundle.bin', str_repeat("\x00", 16), 3000);

        expect(maxSizeByTypeFailures($file))->not->toBeEmpty();
    });

    it('falls back to the global limit when detection fails', function (): void {
        $file = Mockery::mock(UploadedFile::class);
        $file->shouldReceive('isValid')->andReturn(true);
        $file->shouldReceive('getRealPath')->once()->andReturn(false);
        $file->shouldReceive('getSize')->once()->andReturn(3000 * 1024);

        expect(maxSizeByTypeFailures($file))->not->toBeEmpty();
    });

    it('ignores invalid per-type values and uses the global limit', function (mixed $byType): void {
        config()->set('media.limits.max_file_size_by_type', $byType);

        $file = maxSizeByTypeUpload('photo.png', base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg=='), 3000);

        expect(maxSizeByTypeFailures($file))->not->toBeEmpty();
    })->with([
        'map is not an array'        => 'nope',
        'per-type value is negative' => [['image' => -5]],
    ]);

    it('throws when the global limit is invalid and no per-type limit applies', function (mixed $invalid): void {
        config()->set('media.limits.max_file_size_by_type', []);
        config()->set('media.limits.max_file_size', $invalid);

        $file = maxSizeByTypeUpload('bundle.bin', str_repeat("\x00", 16), 10);

        expect(fn (): array => maxSizeByTypeFailures($file))->toThrow(InvalidArgumentException::class);
    })->with([
        'non-numeric'             => 'nope',
        'numeric string from env' => '2048',
    ]);

    it('accepts exactly the limit and rejects one kilobyte over with the built-in message', function (): void {
        $header = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8DwHwAFAAH/q842iQAAAABJRU5ErkJggg==');

        expect(maxSizeByTypeFailures(maxSizeByTypeUpload('photo.png', $header, 2048)))->toBeEmpty();

        $failures = maxSizeByTypeFailures(maxSizeByTypeUpload('photo.png', $header, 2049));

        expect($failures)->toHaveCount(1)
            ->and($failures[0])->toBe(__('validation.max.file', [
                'attribute' => 'file',
                'max'       => 2048,
            ]));
    });
});
