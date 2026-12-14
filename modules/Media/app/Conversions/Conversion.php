<?php

declare(strict_types=1);

namespace Modules\Media\Conversions;

use InvalidArgumentException;
use Modules\Media\Models\Media;

/**
 * Builder for a single media conversion definition.
 *
 * Also parses on-the-fly modifiers (previously MediaModifier) via fromModifiers().
 */
final class Conversion
{
    /** @var array<int, string> */
    public const array ALLOWED_FITS = ['contain', 'cover', 'fill'];

    /** @var array<int, string> */
    public const array ALLOWED_FORMATS = ['webp', 'jpg', 'jpeg', 'png', 'avif', 'gif'];

    public ?int $width = null;

    public ?int $height = null;

    public string $fit = 'contain';

    public bool $fitExplicit = false;

    public string $format = 'webp';

    public int $quality = 80;

    /** @var array<int, string> */
    public array $performOnCollections = [];

    public bool $nonQueued = false;

    public bool $deferred = false;

    /** @var 'default'|'queued'|'nonQueued'|'deferred' */
    public string $queueMode = 'default';

    public bool $keepOriginalImageFormat = false;

    public bool $allowAnimated = false;

    public bool $generateResponsiveImages = false;

    public ?string $background = null;

    public string $position = 'center';

    /** @var list<array{method: string, args: array<int, mixed>}> */
    public array $manipulationPipeline = [];

    public function __construct(public string $name) {}

    public function width(int $width): self
    {
        throw_if($width < 1, InvalidArgumentException::class, 'Width must be at least 1.');

        $this->width = $width;

        return $this;
    }

    public function height(int $height): self
    {
        throw_if($height < 1, InvalidArgumentException::class, 'Height must be at least 1.');

        $this->height = $height;

        return $this;
    }

    public function fit(string $fit): self
    {
        if (! in_array($fit, self::ALLOWED_FITS, true)) {
            throw new InvalidArgumentException('Fit must be one of: '.implode(', ', self::ALLOWED_FITS).'.');
        }

        $this->fit = $fit;
        $this->fitExplicit = true;

        return $this;
    }

    public function format(string $format): self
    {
        $format = strtolower($format);

        if (! in_array($format, self::ALLOWED_FORMATS, true)) {
            throw new InvalidArgumentException('Format must be one of: '.implode(', ', self::ALLOWED_FORMATS).'.');
        }

        $this->format = $format;

        return $this;
    }

    public function quality(int $quality): self
    {
        throw_if($quality < 1 || $quality > 100, InvalidArgumentException::class, 'Quality must be between 1 and 100.');

        $this->quality = $quality;

        return $this;
    }

    /**
     * @param  array<int, string>|string  ...$collections
     */
    public function performOnCollections(array|string ...$collections): self
    {
        $flattened = [];

        foreach ($collections as $collection) {
            foreach (is_array($collection) ? $collection : [$collection] as $name) {
                $flattened[] = $name;
            }
        }

        $this->performOnCollections = $flattened;

        return $this;
    }

    public function queued(): self
    {
        $this->queueMode = 'queued';
        $this->nonQueued = false;
        $this->deferred = false;

        return $this;
    }

    public function nonQueued(): self
    {
        $this->queueMode = 'nonQueued';
        $this->nonQueued = true;
        $this->deferred = false;

        return $this;
    }

    public function deferred(): self
    {
        $this->queueMode = 'deferred';
        $this->deferred = true;
        $this->nonQueued = false;

        return $this;
    }

    public function keepOriginalImageFormat(): self
    {
        $this->keepOriginalImageFormat = true;

        return $this;
    }

    public function allowAnimated(): self
    {
        $this->allowAnimated = true;

        return $this;
    }

    public function withResponsiveImages(bool $generate = true): self
    {
        $this->generateResponsiveImages = $generate;

        return $this;
    }

    public function background(string $color): self
    {
        $normalized = ltrim(strtolower(trim($color)), '#');
        throw_unless(preg_match('/^([0-9a-f]{3}|[0-9a-f]{6})$/', $normalized) === 1, InvalidArgumentException::class, 'Background must be a hex color.');

        $this->background = $normalized;

        return $this;
    }

    public function position(string $position): self
    {
        $normalized = strtolower(trim($position));
        throw_unless(in_array($normalized, ['center', 'top', 'bottom', 'left', 'right', 'top-left', 'top-right', 'bottom-left', 'bottom-right'], true), InvalidArgumentException::class, 'Position must be a known alignment.');

        $this->position = $normalized;

        return $this;
    }

    public function sharpen(int $level = 10): self
    {
        $this->assertLevel($level, 'Sharpen');

        return $this->recordManipulation('sharpen', [$level]);
    }

    public function blur(int $level = 5): self
    {
        $this->assertLevel($level, 'Blur');

        return $this->recordManipulation('blur', [$level]);
    }

    public function grayscale(): self
    {
        return $this->recordManipulation('grayscale', []);
    }

    public function brightness(int $level): self
    {
        throw_if($level < -100 || $level > 100, InvalidArgumentException::class, 'Brightness must be between -100 and 100.');

        return $this->recordManipulation('brightness', [$level]);
    }

    public function contrast(int $level): self
    {
        throw_if($level < -100 || $level > 100, InvalidArgumentException::class, 'Contrast must be between -100 and 100.');

        return $this->recordManipulation('contrast', [$level]);
    }

    public function gamma(float|int $gamma): self
    {
        throw_if($gamma <= 0, InvalidArgumentException::class, 'Gamma must be greater than 0.');

        return $this->recordManipulation('gamma', [(float) $gamma]);
    }

    public function pixelate(int $size): self
    {
        throw_if($size < 1, InvalidArgumentException::class, 'Pixelate size must be at least 1.');

        return $this->recordManipulation('pixelate', [$size]);
    }

    public function tint(string $color): self
    {
        $normalized = ltrim(strtolower(trim($color)), '#');
        throw_unless(preg_match('/^([0-9a-f]{3}|[0-9a-f]{6})$/', $normalized) === 1, InvalidArgumentException::class, 'Tint must be a hex color.');

        return $this->recordManipulation('tint', [$normalized]);
    }

    public function invert(): self
    {
        return $this->recordManipulation('invert', []);
    }

    public function sepia(): self
    {
        return $this->recordManipulation('sepia', []);
    }

    public function rotate(float|int $angle): self
    {
        return $this->recordManipulation('rotate', [(float) $angle]);
    }

    public function flip(): self
    {
        return $this->recordManipulation('flip', []);
    }

    public function flop(): self
    {
        return $this->recordManipulation('flop', []);
    }

    public function crop(int $width, int $height, int $x = 0, int $y = 0): self
    {
        throw_if($width < 1 || $height < 1, InvalidArgumentException::class, 'Crop dimensions must be at least 1.');
        throw_if($x < 0 || $y < 0, InvalidArgumentException::class, 'Crop offsets must not be negative.');

        return $this->recordManipulation('crop', [$width, $height, $x, $y]);
    }

    public function trim(int $tolerance = 0): self
    {
        throw_if($tolerance < 0 || $tolerance > 100, InvalidArgumentException::class, 'Trim tolerance must be between 0 and 100.');

        return $this->recordManipulation('trim', [$tolerance]);
    }

    /**
     * @param  array<int, mixed>  $args
     */
    private function recordManipulation(string $method, array $args): self
    {
        $this->manipulationPipeline[] = ['method' => $method, 'args' => $args];

        return $this;
    }

    private function assertLevel(int $level, string $name): void
    {
        throw_if($level < 0 || $level > 100, InvalidArgumentException::class, "{$name} level must be between 0 and 100.");
    }

    /**
     * Parse on-the-fly modifiers string into a conversion instance.
     *
     * Supports IPX style w_320,f_webp,q_80 and slash style s/320/f/webp.
     */
    public static function fromModifiers(string $modifiers, string $name = 'modifier'): self
    {
        $parsed = self::parseModifiers($modifiers);

        $instance = new self($name);

        if (isset($parsed['w'])) {
            $instance->width((int) $parsed['w']);
        }

        if (isset($parsed['h'])) {
            $instance->height((int) $parsed['h']);
        }

        if (isset($parsed['f'])) {
            $instance->format(strtolower($parsed['f']));
        } elseif (isset($parsed['format'])) {
            $instance->format(strtolower($parsed['format']));
        }

        if (isset($parsed['q'])) {
            $instance->quality((int) $parsed['q']);
        }

        if (isset($parsed['fit'])) {
            $instance->fit($parsed['fit']);
        }

        if (isset($parsed['rotate'])) {
            $instance->rotate($parsed['rotate']);
        }

        if (($parsed['flip'] ?? false) === true) {
            // IPX/Sharp "flip" mirrors vertically, which is flop() in Intervention terms.
            $instance->flop();
        }

        if (($parsed['flop'] ?? false) === true) {
            $instance->flip();
        }

        if (($parsed['grayscale'] ?? false) === true) {
            $instance->grayscale();
        }

        if (isset($parsed['blur'])) {
            $instance->blur($parsed['blur']);
        }

        if (isset($parsed['sharpen'])) {
            $instance->sharpen($parsed['sharpen']);
        }

        if (isset($parsed['gamma'])) {
            $instance->gamma($parsed['gamma']);
        }

        if (isset($parsed['tint'])) {
            $instance->tint($parsed['tint']);
        }

        if (($parsed['negate'] ?? false) === true) {
            $instance->invert();
        }

        if (isset($parsed['brightness'])) {
            $instance->brightness($parsed['brightness']);
        }

        if (isset($parsed['contrast'])) {
            $instance->contrast($parsed['contrast']);
        }

        if (isset($parsed['trim'])) {
            $instance->trim($parsed['trim']);
        }

        if (isset($parsed['extract'])) {
            $parts = explode('_', $parsed['extract']);

            if (count($parts) === 4) {
                $instance->crop((int) $parts[2], (int) $parts[3], (int) $parts[0], (int) $parts[1]);
            }
        }

        if (isset($parsed['pos'])) {
            $instance->position($parsed['pos']);
        }

        if (isset($parsed['background'])) {
            $instance->background($parsed['background']);
        }

        return $instance;
    }

    /**
     * @return array{w?: int, h?: int, s?: string, f?: string, q?: int, fit?: string, format?: string, width?: int, height?: int, rotate?: float, flip?: bool, flop?: bool, grayscale?: bool, blur?: int, sharpen?: int, gamma?: float, tint?: string, negate?: bool, brightness?: int, contrast?: int, trim?: int, extract?: string, pos?: string, background?: string}
     */
    public static function parse(string $modifiers): array
    {
        return self::parseModifiers($modifiers);
    }

    /**
     * @param  array<string, mixed>  $modifiers
     */
    public static function toCacheKey(array $modifiers, string $version): string
    {
        ksort($modifiers);

        return hash('xxh128', $version.'|'.json_encode($modifiers));
    }

    /**
     * Build the storage path for a derived on-demand conversion.
     *
     * @param  array<string, mixed>  $modifiers
     */
    public static function derivedPath(Media $media, array $modifiers, string $cacheKey, string $format): string
    {
        /** @var int<1, 2000>|null $width */
        $width = isset($modifiers['w']) && is_int($modifiers['w']) ? $modifiers['w'] : null;
        /** @var int<1, 2000>|null $height */
        $height = isset($modifiers['h']) && is_int($modifiers['h']) ? $modifiers['h'] : null;
        $fit = isset($modifiers['fit']) && is_string($modifiers['fit']) ? $modifiers['fit'] : null;
        /** @var int<1, 100> $quality */
        $quality = isset($modifiers['q']) && is_int($modifiers['q']) ? $modifiers['q'] : 80;

        $readableParts = [];

        if ($width !== null) {
            $readableParts[] = "w{$width}";
        }

        if ($height !== null) {
            $readableParts[] = "h{$height}";
        }

        if ($format !== '') {
            $readableParts[] = "f_{$format}";
        }

        if ($quality !== 80) {
            $readableParts[] = "q{$quality}";
        }

        if ($fit !== null) {
            $readableParts[] = "fit_{$fit}";
        }

        foreach (['rotate', 'blur', 'sharpen', 'gamma', 'tint', 'brightness', 'contrast', 'trim', 'extract', 'pos', 'background'] as $extraKey) {
            if (isset($modifiers[$extraKey]) && is_scalar($modifiers[$extraKey])) {
                $readableParts[] = "{$extraKey}_{$modifiers[$extraKey]}";
            }
        }

        foreach (['flip', 'flop', 'grayscale', 'negate'] as $flagKey) {
            if (($modifiers[$flagKey] ?? false) === true) {
                $readableParts[] = $flagKey;
            }
        }

        $readable = implode('-', $readableParts);

        if ($readable === '') {
            $readable = 'original';
        }

        $extension = $format;

        return $media->getDerivedConversionsDirectory().'/'.$readable.'-'.substr($cacheKey, 0, 8).'.'.$extension;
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
                        $parsedW = self::parseInt($value);
                        if ($parsedW !== null) {
                            $result['w'] = $parsedW;
                        }

                        break;
                    case 'h':
                    case 'height':
                        $parsedH = self::parseInt($value);
                        if ($parsedH !== null) {
                            $result['h'] = $parsedH;
                        }

                        break;
                    case 'f':
                    case 'format':
                        $result['f'] = strtolower($value);
                        $result['format'] = strtolower($value);
                        break;
                    case 'q':
                    case 'quality':
                        $parsedQ = self::parseInt($value);
                        if ($parsedQ !== null) {
                            $result['q'] = $parsedQ;
                        }

                        break;
                    case 'fit':
                        $fit = strtolower($value);
                        $result['fit'] = match ($fit) {
                            'inside' => 'contain',
                            'outside' => 'cover',
                            default => $fit,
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
            $parts = explode('/', $modifiers);
            $first = $parts[0];

            if (preg_match('/^\d+$/', $first) === 1) {
                $result['w'] = (int) $first;
                array_shift($parts);
            } elseif (preg_match('/^\d+x\d+$/', $first) === 1) {
                [$w, $h] = explode('x', $first, 2);
                $result['w'] = (int) $w;
                $result['h'] = (int) $h;
                array_shift($parts);
            } elseif ($first === 's' && isset($parts[1]) && preg_match('/^\d+$/', $parts[1]) === 1) {
                $result['s'] = $parts[1];
                $result['w'] = (int) $parts[1];
                array_shift($parts);
                array_shift($parts);
            } elseif ($first === 's' && isset($parts[1]) && preg_match('/^\d+x\d+$/', $parts[1]) === 1) {
                $result['s'] = $parts[1];
                [$w, $h] = explode('x', $parts[1], 2);
                $result['w'] = (int) $w;
                $result['h'] = (int) $h;
                array_shift($parts);
                array_shift($parts);
            }

            $counter = count($parts);

            for ($i = 0; $i < $counter; $i += 2) {
                $key = $parts[$i];
                $value = $parts[$i + 1] ?? null;

                if ($value === null) {
                    continue;
                }

                $key = strtolower($key);
                $value = strtolower($value);

                switch ($key) {
                    case 'w':
                        $result['w'] = (int) $value;
                        break;
                    case 'h':
                        $result['h'] = (int) $value;
                        break;
                    case 's':
                        $result['s'] = $value;
                        if (str_contains($value, 'x')) {
                            [$w, $h] = explode('x', $value, 2);
                            $result['w'] = (int) $w;
                            $result['h'] = (int) $h;
                        } else {
                            $result['w'] = (int) $value;
                        }

                        break;
                    case 'f':
                    case 'format':
                        $result['f'] = $value;
                        $result['format'] = $value;
                        break;
                    case 'q':
                    case 'quality':
                        $result['q'] = (int) $value;
                        break;
                    case 'fit':
                        $result['fit'] = match ($value) {
                            'inside' => 'contain',
                            'outside' => 'cover',
                            default => $value,
                        };
                        break;
                    default:
                        throw new InvalidArgumentException("Unsupported modifier [{$key}].");
                }
            }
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

        if (isset($result['f']) && ! in_array($result['f'], self::ALLOWED_FORMATS, true)) {
            throw new InvalidArgumentException('Format must be one of: '.implode(', ', self::ALLOWED_FORMATS).'.');
        }

        throw_if(isset($result['q']) && ($result['q'] < 1 || $result['q'] > 100), InvalidArgumentException::class, 'Quality must be between 1 and 100.');

        if (isset($result['fit']) && ! in_array($result['fit'], self::ALLOWED_FITS, true)) {
            throw new InvalidArgumentException('Fit must be one of: '.implode(', ', self::ALLOWED_FITS).'.');
        }

        throw_if($result === [], InvalidArgumentException::class, 'At least one modifier must be provided.');

        return $result;
    }

    private static function parseInt(string $value): ?int
    {
        $int = filter_var(trim($value), FILTER_VALIDATE_INT);

        return $int === false ? null : (int) $int;
    }
}
