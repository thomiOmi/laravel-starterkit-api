<?php

declare(strict_types=1);

use Illuminate\Http\UploadedFile;
use Illuminate\Image\Image;
use Illuminate\Support\Facades\Image as ImageFacade;
use Modules\Media\Support\Conversions\Manipulations;

covers(Manipulations::class);

describe('Manipulations', function (): void {
    function manipImage(): Image
    {
        return ImageFacade::fromUpload(UploadedFile::fake()->image('manip.jpg', 10, 10));
    }

    function manipIsGrey(string $hex): bool
    {
        $hex = strtolower(ltrim($hex, '#'));

        if (strlen($hex) !== 6) {
            return false;
        }

        [$red, $green, $blue] = str_split($hex, 2);

        return $red === $green && $green === $blue;
    }

    it('applies grayscale via filter', function (): void {
        $source = manipImage();
        $before = $source->toBytes();

        $result = Manipulations::apply($source, ['filter' => 'grayscale']);

        expect($result->toBytes())->not->toBe($before)
            ->and(manipIsGrey($result->dominantColor()))->toBeTrue();
    });

    it('rejects unknown filters', function (): void {
        expect(fn (): Image => Manipulations::apply(manipImage(), ['filter' => 'sepia']))
            ->toThrow(InvalidArgumentException::class, 'Unsupported image filter [sepia].');
    });

    it('rejects non-string filters', function (): void {
        expect(fn (): Image => Manipulations::apply(manipImage(), ['filter' => 123]))
            ->toThrow(InvalidArgumentException::class, 'Image filter must be a string.');
    });

    it('applies blur and sharpen within bounds', function (): void {
        $source = manipImage();
        $before = $source->toBytes();

        $result = Manipulations::apply($source, ['blur' => 5, 'sharpen' => 3]);

        expect($result->toBytes())->not->toBe($before);
    });

    it('rejects non-integer blur level', function (): void {
        expect(fn (): Image => Manipulations::apply(manipImage(), ['blur' => 'high']))
            ->toThrow(InvalidArgumentException::class, 'Image blur level must be an integer.');
    });

    it('rejects out of bounds blur level', function (): void {
        expect(fn (): Image => Manipulations::apply(manipImage(), ['blur' => 101]))
            ->toThrow(InvalidArgumentException::class, 'Image blur level must be between 0 and 100.');
    });

    it('rejects out of bounds sharpen level', function (): void {
        expect(fn (): Image => Manipulations::apply(manipImage(), ['sharpen' => -1]))
            ->toThrow(InvalidArgumentException::class, 'Image sharpen level must be between 0 and 100.');
    });

    it('applies rotate with numeric angle', function (): void {
        $source = manipImage();
        $before = $source->toBytes();

        $result = Manipulations::apply($source, ['rotate' => 90]);

        expect($result->toBytes())->not->toBe($before)
            ->and($result->dimensions())->toHaveCount(2);
    });

    it('rejects non-numeric rotate angle', function (): void {
        expect(fn (): Image => Manipulations::apply(manipImage(), ['rotate' => 'left']))
            ->toThrow(InvalidArgumentException::class, 'Image rotation angle must be numeric.');
    });

    it('rejects unknown filters in the legacy pipeline', function (): void {
        expect(fn (): array => Manipulations::legacyToPipeline(['filter' => 'sepia']))
            ->toThrow(InvalidArgumentException::class, 'Unsupported image filter [sepia].');
    });

    it('rejects non-string filters in the legacy pipeline', function (): void {
        expect(fn (): array => Manipulations::legacyToPipeline(['filter' => 123]))
            ->toThrow(InvalidArgumentException::class, 'Image filter must be a string.');
    });

    it('normalizes every supported legacy manipulation', function (): void {
        $operations = Manipulations::legacyToPipeline([
            'filter'  => 'grayscale',
            'blur'    => 5,
            'sharpen' => 3,
            'rotate'  => 90,
        ]);

        expect($operations)->toBe([
            ['method' => 'grayscale', 'args' => []],
            ['method' => 'blur', 'args' => [5]],
            ['method' => 'sharpen', 'args' => [3]],
            ['method' => 'rotate', 'args' => [90.0]],
        ]);
    });

    it('returns the image unchanged when no manipulations are present', function (): void {
        $source = manipImage();
        $before = $source->toBytes();

        $result = Manipulations::apply($source, []);

        expect($result->toBytes())->toBe($before);
    });
});
