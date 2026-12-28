<?php

declare(strict_types=1);

namespace Modules\Media\Support\Conversions;

use InvalidArgumentException;
use Modules\Media\Enums\Fit;
use Modules\Media\Enums\ImageFormat;

/**
 * Parses on-the-fly modifier strings into a normalized modifier array.
 *
 * The IPX style (w_320,f_webp,q_80) is supported; slash-style modifiers
 * (s/320/f/webp) are rejected. Width and height are capped, every value is
 * validated against the same enums the fluent conversion API uses, and
 * unknown keys are rejected.
 */
final class ConversionModifierParser
{
    /**
     * @return array{w?: int, h?: int, s?: string, f?: string, q?: int, fit?: string, format?: string, width?: int, height?: int, rotate?: float, flip?: bool, flop?: bool, grayscale?: bool, blur?: int, sharpen?: int, gamma?: float, tint?: string, negate?: bool, brightness?: int, contrast?: int, trim?: int, extract?: string, pos?: string, background?: string}
     */
    public static function parse(string $modifiers): array
    {
        return self::parseModifiers($modifiers);
    }

    /**
     * @return array{w?: int, h?: int, s?: string, f?: string, q?: int, fit?: string, format?: string, width?: int, height?: int, rotate?: float, flip?: bool, flop?: bool, grayscale?: bool, blur?: int, sharpen?: int, gamma?: float, tint?: string, negate?: bool, brightness?: int, contrast?: int, trim?: int, extract?: string, pos?: string, background?: string}
     */
    private static function parseModifiers(string $modifiers): array
    {
        $modifiers = trim($modifiers, '/');

        throw_if($modifiers === '', InvalidArgumentException::class, 'Modifiers cannot be empty.');

        /** @var array{w?: int, h?: int, s?: string, f?: string, q?: int, fit?: string, format?: string, width?: int, height?: int, rotate?: float, flip?: bool, flop?: bool, grayscale?: bool, blur?: int, sharpen?: int, gamma?: float, tint?: string, negate?: bool, brightness?: int, contrast?: int, trim?: int, extract?: string, pos?: string, background?: string} $result */
        $result = [];
        $isIpxStyle = str_contains($modifiers, ',') || str_contains($modifiers, '_');

        if ($isIpxStyle) {
            foreach (explode(',', $modifiers) as $part) {
                $part = trim($part);

                if ($part === '') {
                    continue;
                }

                [$key, $value] = array_pad(explode('_', $part, 2), 2, null);

                $key = strtolower((string) $key);

                if ($value === null) {
                    if (in_array($key, ['grayscale', 'flip', 'flop', 'negate'], true)) {
                        $result[$key] = true;

                        continue;
                    }

                    throw new InvalidArgumentException("Unsupported modifier [{$key}].");
                }

                $value = trim($value);

                switch ($key) {
                    case 's':
                    case 'resize':
                        $result['s'] = $value;
                        if (str_contains($value, 'x')) {
                            [$w, $h] = explode('x', $value, 2);
                            $parsedW = self::parseInt($w);
                            $parsedH = self::parseInt($h);
                            if ($parsedW !== null) {
                                $result['w'] = $parsedW;
                            }

                            if ($parsedH !== null) {
                                $result['h'] = $parsedH;
                            }
                        } else {
                            $parsedW = self::parseInt($value);
                            if ($parsedW !== null) {
                                $result['w'] = $parsedW;
                            }
                        }

                        break;
                    case 'w':
                    case 'width':
                        $result['w'] = self::parseRequiredInt($key, $value);

                        break;
                    case 'h':
                    case 'height':
                        $result['h'] = self::parseRequiredInt($key, $value);

                        break;
                    case 'f':
                    case 'format':
                        $result['f'] = strtolower($value);
                        $result['format'] = strtolower($value);
                        break;
                    case 'q':
                    case 'quality':
                        $result['q'] = self::parseRequiredInt($key, $value);

                        break;
                    case 'fit':
                        $fit = strtolower($value);
                        $result['fit'] = match ($fit) {
                            'inside'  => 'contain',
                            'outside' => 'cover',
                            default   => $fit,
                        };
                        break;
                    case 'rotate':
                        throw_unless(is_numeric($value), InvalidArgumentException::class, 'Rotate angle must be numeric.');
                        $result['rotate'] = (float) $value;
                        break;
                    case 'blur':
                    case 'sharpen':
                        $level = self::parseInt($value);
                        throw_if($level === null || $level < 0 || $level > 100, InvalidArgumentException::class, ucfirst($key).' level must be between 0 and 100.');
                        $result[$key] = $level;
                        break;
                    case 'gamma':
                        throw_unless(is_numeric($value) && (float) $value > 0, InvalidArgumentException::class, 'Gamma must be greater than 0.');
                        throw_if((float) $value > 10, InvalidArgumentException::class, 'Gamma must be between 0 and 10.');
                        $result['gamma'] = (float) $value;
                        break;
                    case 'tint':
                        $tint = ltrim(strtolower($value), '#');
                        throw_unless(preg_match('/^([0-9a-f]{3}|[0-9a-f]{6})$/', $tint) === 1, InvalidArgumentException::class, 'Tint must be a hex color.');
                        $result['tint'] = $tint;
                        break;
                    case 'brightness':
                    case 'contrast':
                        $level = self::parseInt($value);
                        throw_if($level === null || $level < -100 || $level > 100, InvalidArgumentException::class, ucfirst($key).' must be between -100 and 100.');
                        $result[$key] = $level;
                        break;
                    case 'trim':
                        $level = self::parseInt($value);
                        throw_if($level === null || $level < 0 || $level > 100, InvalidArgumentException::class, 'Trim tolerance must be between 0 and 100.');
                        $result['trim'] = $level;
                        break;
                    case 'extract':
                        $extractParts = explode('_', $value);
                        throw_unless(count($extractParts) === 4 && array_reduce($extractParts, fn ($carry, $part): bool => $carry && self::parseInt($part) !== null, true) && (int) $extractParts[2] > 0 && (int) $extractParts[3] > 0, InvalidArgumentException::class, 'Extract must be left_top_width_height.');
                        throw_if((int) $extractParts[2] > 2000 || (int) $extractParts[3] > 2000, InvalidArgumentException::class, 'Extract width and height must be between 1 and 2000.');
                        throw_if((int) $extractParts[0] < 0 || (int) $extractParts[0] > 2000 || (int) $extractParts[1] < 0 || (int) $extractParts[1] > 2000, InvalidArgumentException::class, 'Extract offset must be between 0 and 2000.');
                        $result['extract'] = $value;
                        break;
                    case 'pos':
                    case 'position':
                        $pos = strtolower($value);
                        throw_unless(in_array($pos, ['center', 'top', 'bottom', 'left', 'right', 'top-left', 'top-right', 'bottom-left', 'bottom-right'], true), InvalidArgumentException::class, 'Position must be a known alignment.');
                        $result['pos'] = $pos;
                        break;
                    case 'b':
                    case 'background':
                        $background = ltrim(strtolower($value), '#');
                        throw_unless(preg_match('/^([0-9a-f]{3}|[0-9a-f]{6})$/', $background) === 1, InvalidArgumentException::class, 'Background must be a hex color.');
                        $result['background'] = $background;
                        break;
                    case 'grayscale':
                    case 'flip':
                    case 'flop':
                    case 'negate':
                        $result[$key] = true;
                        break;
                    default:
                        throw new InvalidArgumentException("Unsupported modifier [{$key}].");
                }
            }
        } else {
            throw new InvalidArgumentException('Modifiers must use the IPX style, for example w_320,f_webp.');
        }

        if (array_key_exists('format', $result) && ! array_key_exists('f', $result)) {
            $result['f'] = $result['format'];
        }

        if (array_key_exists('f', $result) && ! array_key_exists('format', $result)) {
            $result['format'] = $result['f'];
        }

        if (array_key_exists('w', $result)) {
            $result['width'] = $result['w'];
        }

        if (array_key_exists('h', $result)) {
            $result['height'] = $result['h'];
        }

        throw_if(isset($result['w']) && ($result['w'] < 1 || $result['w'] > 2000), InvalidArgumentException::class, 'Width must be between 1 and 2000.');

        throw_if(isset($result['h']) && ($result['h'] < 1 || $result['h'] > 2000), InvalidArgumentException::class, 'Height must be between 1 and 2000.');

        if (isset($result['f'])) {
            ImageFormat::fromName($result['f']);
        }

        throw_if(isset($result['q']) && ($result['q'] < 1 || $result['q'] > 100), InvalidArgumentException::class, 'Quality must be between 1 and 100.');

        if (isset($result['fit'])) {
            Fit::fromName($result['fit']);
        }

        throw_if($result === [], InvalidArgumentException::class, 'At least one modifier must be provided.');

        return $result;
    }

    private static function parseInt(string $value): ?int
    {
        $int = filter_var(trim($value), FILTER_VALIDATE_INT);

        return $int === false ? null : (int) $int;
    }

    /**
     * Parse a numeric modifier that must be present and valid.
     */
    private static function parseRequiredInt(string $key, string $value): int
    {
        $int = self::parseInt($value);
        throw_if($int === null, InvalidArgumentException::class, ucfirst($key).' must be an integer.');

        return $int;
    }
}
