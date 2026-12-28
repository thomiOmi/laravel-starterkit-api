<?php

declare(strict_types=1);

use Modules\Media\Enums\Fit;
use Modules\Media\Enums\ImageFormat;
use Modules\Media\Models\Media;
use Modules\Media\Support\Conversions\Conversion;
use Modules\Media\Support\Conversions\ConversionModifierParser;
use Modules\Media\Support\Conversions\Manipulations;
use Modules\Media\Support\Image\MediaImageFactory;

covers(Conversion::class);
covers(ConversionModifierParser::class);

/**
 * @return array{0: int, 1: int, 2: int} Rgb channels of the top-left pixel.
 */
function topLeftPixelAfter(Conversion $conversion): array
{
    $allocate = static function (GdImage $image, int $red, int $green, int $blue): int {
        $color = imagecolorallocate($image, $red, $green, $blue);
        throw_unless(is_int($color), RuntimeException::class, 'Test color could not be allocated.');

        return $color;
    };

    $source = imagecreatetruecolor(2, 2);
    imagefill($source, 0, 0, $allocate($source, 255, 255, 255));
    imagesetpixel($source, 0, 0, $allocate($source, 255, 0, 0));
    imagesetpixel($source, 1, 0, $allocate($source, 0, 255, 0));
    imagesetpixel($source, 0, 1, $allocate($source, 0, 0, 255));

    $path = tempnam(sys_get_temp_dir(), 'media-flip');
    throw_unless(is_string($path), RuntimeException::class, 'Temporary image could not be created.');
    imagepng($source, $path);
    imagedestroy($source);

    try {
        $image = MediaImageFactory::make()->decodePath($path);
        $encoded = Manipulations::applyPipeline($image, $conversion->manipulationPipeline)
            ->encodeUsingFormat(ImageFormat::Png->interventionFormat())
            ->toString();
        $decoded = imagecreatefromstring($encoded);
        throw_unless($decoded instanceof GdImage, RuntimeException::class, 'Flipped image could not be decoded.');
        $rgb = imagecolorat($decoded, 0, 0);
        imagedestroy($decoded);

        return [($rgb >> 16) & 0xFF, ($rgb >> 8) & 0xFF, $rgb & 0xFF];
    } finally {
        @unlink($path);
    }
}

describe('Conversion builder', function (): void {
    it('accepts valid width height fit format and quality', function (): void {
        $conversion = new Conversion('thumb')
            ->width(320)
            ->height(200)
            ->fit('cover')
            ->format('jpg')
            ->quality(85);

        expect($conversion->width)->toBe(320)
            ->and($conversion->height)->toBe(200)
            ->and($conversion->fit)->toBe(Fit::Cover)
            ->and($conversion->format)->toBe(ImageFormat::Jpeg)
            ->and($conversion->quality)->toBe(85);
    });

    it('rejects non-positive width and accepts dimensions beyond the former bounds', function (): void {
        expect(fn (): Conversion => new Conversion('thumb')->width(0))
            ->toThrow(InvalidArgumentException::class, 'Width must be at least 1.')
            ->and((new Conversion('thumb')->width(31))->width)->toBe(31)
            ->and((new Conversion('thumb')->width(5000))->width)->toBe(5000);
    });

    it('rejects non-positive height and accepts dimensions beyond the former bounds', function (): void {
        expect(fn (): Conversion => new Conversion('thumb')->height(0))
            ->toThrow(InvalidArgumentException::class, 'Height must be at least 1.')
            ->and((new Conversion('thumb')->height(5000))->height)->toBe(5000);
    });

    it('rejects unknown fit values', function (): void {
        expect(fn (): Conversion => new Conversion('thumb')->fit('stretch'))
            ->toThrow(InvalidArgumentException::class, 'Fit must be one of: contain, cover, fill.');
    });

    it('rejects unsupported formats', function (): void {
        expect(fn (): Conversion => new Conversion('thumb')->format('tiff'))
            ->toThrow(InvalidArgumentException::class, 'Format must be one of: webp, jpg, jpeg, png, avif, gif.');
    });

    it('normalizes format to lowercase', function (): void {
        $conversion = new Conversion('thumb')->format('JPG');

        expect($conversion->format)->toBe(ImageFormat::Jpeg);
    });

    it('rejects out of bounds quality', function (): void {
        expect(fn (): Conversion => new Conversion('thumb')->quality(0))
            ->toThrow(InvalidArgumentException::class, 'Quality must be between 1 and 100.')
            ->and(fn (): Conversion => new Conversion('thumb')->quality(101))->toThrow(InvalidArgumentException::class, 'Quality must be between 1 and 100.');
    });

    it('aligns fluent flip and flop with their documented mirror directions', function (): void {
        expect(topLeftPixelAfter((new Conversion('test'))->flip()))->toBe([0, 0, 255])
            ->and(topLeftPixelAfter((new Conversion('test'))->flop()))->toBe([0, 255, 0])
            ->and(topLeftPixelAfter(Conversion::fromParsed(['flip' => true])))->toBe([0, 0, 255])
            ->and(topLeftPixelAfter(Conversion::fromParsed(['flop' => true])))->toBe([0, 255, 0]);
    });
});

describe('Conversion modifiers', function (): void {
    it('rejects numeric modifiers that do not parse as integers', function (string $modifier): void {
        expect(fn (): array => ConversionModifierParser::parse($modifier))
            ->toThrow(InvalidArgumentException::class, 'must be an integer');
    })->with(['w_abc', 'h_abc', 'q_abc', 'width_abc', 'height_abc', 'quality_abc']);

    it('parses ipx style modifiers with fit', function (): void {
        $parsed = ConversionModifierParser::parse('w_320,h_200,f_webp,q_80,fit_cover');

        expect($parsed)->toMatchArray([
            'w'   => 320,
            'h'   => 200,
            'f'   => 'webp',
            'q'   => 80,
            'fit' => 'cover',
        ]);
    });

    it('rejects the legacy slash style', function (string $modifiers): void {
        expect(fn (): array => ConversionModifierParser::parse($modifiers))
            ->toThrow(InvalidArgumentException::class, 'Modifiers must use the IPX style, for example w_320,f_webp.');
    })->with([
        'size and fit'            => ['320x200/fit/cover/f/jpg'],
        's shorthand'             => ['s/320'],
        's shorthand with height' => ['s/320x200'],
        's shorthand with fit'    => ['s/320x200/fit/cover'],
    ]);

    it('rejects invalid fit in modifiers', function (): void {
        expect(fn (): array => ConversionModifierParser::parse('w_320,fit_stretch'))
            ->toThrow(InvalidArgumentException::class, 'Fit must be one of: contain, cover, fill.');
    });

    it('rejects invalid format in modifiers', function (): void {
        expect(fn (): array => ConversionModifierParser::parse('w_320,f_tiff'))
            ->toThrow(InvalidArgumentException::class, 'Format must be one of: webp, jpg, jpeg, png, avif, gif.');
    });

    it('parses the ipx s and resize shorthands with and without a height', function (string $modifiers, array $expected): void {
        expect(ConversionModifierParser::parse($modifiers))->toMatchArray($expected);
    })->with([
        's_320'            => ['s_320', ['s' => '320', 'w' => 320]],
        's_320x200'        => ['s_320x200', ['s' => '320x200', 'w' => 320, 'h' => 200]],
        'resize_320'       => ['resize_320', ['s' => '320', 'w' => 320]],
        'resize_320x200'   => ['resize_320x200', ['s' => '320x200', 'w' => 320, 'h' => 200]],
        's_320x200,f_webp' => ['s_320x200,f_webp', ['s' => '320x200', 'w' => 320, 'h' => 200, 'f' => 'webp']],
    ]);

    it('rejects extract dimensions above the maximum', function (): void {
        expect(fn (): array => ConversionModifierParser::parse('extract_0_0_5000_100'))
            ->toThrow(InvalidArgumentException::class, 'Extract width and height must be between 1 and 2000.');
    });

    it('rejects negative or oversized extract offsets', function (): void {
        expect(fn (): array => ConversionModifierParser::parse('extract_-1_0_100_100'))
            ->toThrow(InvalidArgumentException::class, 'Extract offset must be between 0 and 2000.')
            ->and(fn (): array => ConversionModifierParser::parse('extract_0_3000_100_100'))
            ->toThrow(InvalidArgumentException::class, 'Extract offset must be between 0 and 2000.');
    });

    it('rejects gamma above the maximum', function (): void {
        expect(fn (): array => ConversionModifierParser::parse('gamma_99'))
            ->toThrow(InvalidArgumentException::class, 'Gamma must be between 0 and 10.');
    });

    it('rejects empty modifiers', function (): void {
        expect(fn (): array => ConversionModifierParser::parse(''))
            ->toThrow(InvalidArgumentException::class, 'Modifiers cannot be empty.');
    });

    it('builds a conversion from modifiers including fit', function (): void {
        $conversion = Conversion::fromModifiers('w_320,f_webp,q_70,fit_cover');

        expect($conversion->width)->toBe(320)
            ->and($conversion->format)->toBe(ImageFormat::Webp)
            ->and($conversion->quality)->toBe(70)
            ->and($conversion->fit)->toBe(Fit::Cover);
    });

    it('changes derived file name when fit differs', function (): void {
        $modifiers = ['w' => 320, 'fit' => 'cover'];
        $withCover = Conversion::derivedFileName($modifiers, 'abc123456789', 'webp');

        $modifiers['fit'] = 'contain';
        $withContain = Conversion::derivedFileName($modifiers, 'abc123456789', 'webp');

        expect($withCover)->toContain('fit_cover')
            ->and($withContain)->toContain('fit_contain')
            ->and($withCover)->not->toBe($withContain);
    });

    it('builds the derived path inside the media derived conversions directory', function (): void {
        $media = new Media;
        $media->forceFill(['id' => 'm1']);

        $path = $media->getDerivedConversionsDirectory().'/'.Conversion::derivedFileName(['w' => 320], 'abc123456789', 'webp');

        expect($path)->toStartWith('conversions/derived/m1/');
    });
});
