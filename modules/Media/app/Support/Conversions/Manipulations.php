<?php

declare(strict_types=1);

namespace Modules\Media\Support\Conversions;

use Illuminate\Image\Image;
use Intervention\Image\Direction;
use Intervention\Image\Interfaces\ImageInterface;
use InvalidArgumentException;

/**
 * Applies the supported image manipulations to an image instance.
 */
final class Manipulations
{
    /**
     * @param  array<string, mixed>  $manipulations
     */
    public static function apply(Image $image, array $manipulations): Image
    {
        $filter = $manipulations['filter'] ?? null;

        if ($filter !== null) {
            throw_unless(is_string($filter), InvalidArgumentException::class, 'Image filter must be a string.');

            $image = match (strtolower($filter)) {
                'grayscale' => $image->grayscale(),
                default => throw new InvalidArgumentException("Unsupported image filter [{$filter}]."),
            };
        }

        if (($manipulations['grayscale'] ?? false) === true) {
            $image = $image->grayscale();
        }

        foreach (['blur', 'sharpen'] as $operation) {
            if (! array_key_exists($operation, $manipulations)) {
                continue;
            }

            $level = $manipulations[$operation];

            throw_unless(is_int($level), InvalidArgumentException::class, "Image {$operation} level must be an integer.");

            throw_if($level < 0 || $level > 100, InvalidArgumentException::class, "Image {$operation} level must be between 0 and 100.");

            $image = $operation === 'blur'
                ? $image->blur($level)
                : $image->sharpen($level);
        }

        if (array_key_exists('rotate', $manipulations)) {
            $angle = $manipulations['rotate'];

            throw_if(! is_int($angle) && ! is_float($angle), InvalidArgumentException::class, 'Image rotation angle must be numeric.');

            $image = $image->rotate((float) $angle);
        }

        return $image;
    }

    /**
     * Translate the legacy associative manipulations array into pipeline operations.
     *
     * @param  array<string, mixed>  $manipulations
     * @return list<array{method: string, args: array<int, mixed>}>
     */
    public static function legacyToPipeline(array $manipulations): array
    {
        $operations = [];
        $filter = $manipulations['filter'] ?? null;

        if (is_string($filter) && strtolower($filter) === 'grayscale') {
            $operations[] = ['method' => 'grayscale', 'args' => []];
        }

        if (($manipulations['grayscale'] ?? false) === true) {
            $operations[] = ['method' => 'grayscale', 'args' => []];
        }

        foreach (['blur', 'sharpen'] as $operation) {
            if (array_key_exists($operation, $manipulations)) {
                $level = $manipulations[$operation];
                throw_unless(is_int($level), InvalidArgumentException::class, "Image {$operation} level must be an integer.");
                throw_if($level < 0 || $level > 100, InvalidArgumentException::class, "Image {$operation} level must be between 0 and 100.");
                $operations[] = ['method' => $operation, 'args' => [$level]];
            }
        }

        if (array_key_exists('rotate', $manipulations)) {
            $angle = $manipulations['rotate'];
            throw_if(! is_int($angle) && ! is_float($angle), InvalidArgumentException::class, 'Image rotation angle must be numeric.');
            $operations[] = ['method' => 'rotate', 'args' => [(float) $angle]];
        }

        return $operations;
    }

    /**
     * Apply recorded pipeline operations to an Intervention image.
     *
     * Tint and sepia have no direct Intervention equivalent: tint is applied
     * as grayscale followed by a colorize toward the target color, and sepia
     * as grayscale followed by the classic warm colorize offsets. Both are
     * documented approximations of the Sharp operations of the same name.
     *
     * @param  list<array{method: string, args: array<int, mixed>}>  $operations
     */
    public static function applyPipeline(ImageInterface $image, array $operations): ImageInterface
    {
        $intArg = static function (array $args, int $index, int $default): int {
            $value = $args[$index] ?? null;

            return is_numeric($value) ? (int) $value : $default;
        };
        $floatArg = static function (array $args, int $index, float $default): float {
            $value = $args[$index] ?? null;

            return is_numeric($value) ? (float) $value : $default;
        };
        $stringArg = static function (array $args, int $index, string $default): string {
            $value = $args[$index] ?? null;

            return is_string($value) ? $value : $default;
        };

        foreach ($operations as $operation) {
            $method = $operation['method'];
            $args = $operation['args'];

            $image = match ($method) {
                'sharpen' => $image->sharpen($intArg($args, 0, 10)),
                'blur' => $image->blur($intArg($args, 0, 5)),
                'grayscale' => $image->grayscale(),
                'brightness' => $image->brightness($intArg($args, 0, 0)),
                'contrast' => $image->contrast($intArg($args, 0, 0)),
                'gamma' => $image->gamma($floatArg($args, 0, 1.0)),
                'pixelate' => $image->pixelate($intArg($args, 0, 1)),
                'invert' => $image->invert(),
                'rotate' => $image->rotate($floatArg($args, 0, 0.0)),
                'flip' => $image->flip(Direction::HORIZONTAL),
                'flop' => $image->flip(Direction::VERTICAL),
                'crop' => $image->crop($intArg($args, 0, 1), $intArg($args, 1, 1), $intArg($args, 2, 0), $intArg($args, 3, 0)),
                'trim' => $image->trim($intArg($args, 0, 0)),
                'tint' => self::applyTint($image, $stringArg($args, 0, '000000')),
                'sepia' => $image->grayscale()->colorize(112, 66, 20),
                default => throw new InvalidArgumentException("Unsupported image manipulation [{$method}]."),
            };
        }

        return $image;
    }

    private static function applyTint(ImageInterface $image, string $hex): ImageInterface
    {
        $normalized = ltrim(strtolower($hex), '#');

        if (strlen($normalized) === 3) {
            $normalized = $normalized[0].$normalized[0].$normalized[1].$normalized[1].$normalized[2].$normalized[2];
        }

        $red = (int) hexdec(substr($normalized, 0, 2));
        $green = (int) hexdec(substr($normalized, 2, 2));
        $blue = (int) hexdec(substr($normalized, 4, 2));

        // Colorize offsets are percentages relative to neutral grey; map each
        // target channel (0-255) onto the -100..100 offset range around mid-grey.
        $toOffset = static fn (int $channel): int => (int) round(($channel / 255) * 200 - 100);

        return $image->grayscale()->colorize($toOffset($red), $toOffset($green), $toOffset($blue));
    }
}
