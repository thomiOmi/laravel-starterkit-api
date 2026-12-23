<?php

declare(strict_types=1);

namespace Modules\Media\Support\Conversions;

use InvalidArgumentException;
use Modules\Media\Contracts\ConversionDefinition;
use Modules\Media\Enums\Fit;
use Modules\Media\Enums\ImageFormat;

/**
 * Definition of one media conversion, named or anonymous.
 *
 * Collects sizing (width/height/fit), output (format/quality), scope
 * (performOnCollections), execution mode (queued/nonQueued/deferred),
 * responsive opt-in, animation policy, and a recorded manipulation pipeline
 * that ConversionService applies. The same class parses on-the-fly
 * modifier strings through fromModifiers().
 */
final class Conversion implements ConversionDefinition
{
    public string $name {
        get => $this->nameValue;
        set {
            $this->nameValue = $value;
        }
    }

    public ?int $width {
        get => $this->widthValue;
        set {
            $this->widthValue = $value;
        }
    }

    public ?int $height {
        get => $this->heightValue;
        set {
            $this->heightValue = $value;
        }
    }

    public Fit $fit {
        get => $this->fitValue;
        set {
            $this->fitValue = $value;
        }
    }

    public bool $fitExplicit {
        get => $this->fitExplicitValue;
        set {
            $this->fitExplicitValue = $value;
        }
    }

    public ImageFormat $format {
        get => $this->formatValue;
        set {
            $this->formatValue = $value;
        }
    }

    public int $quality {
        get => $this->qualityValue;
        set {
            $this->qualityValue = $value;
        }
    }

    /** @var array<int, string> */
    public array $performOnCollections {
        get => $this->performOnCollectionsValue;
        set {
            $this->performOnCollectionsValue = $value;
        }
    }

    public bool $nonQueued {
        get => $this->nonQueuedValue;
        set {
            $this->nonQueuedValue = $value;
        }
    }

    public bool $deferred {
        get => $this->deferredValue;
        set {
            $this->deferredValue = $value;
        }
    }

    public string $queueMode {
        get => $this->queueModeValue;
        set {
            $this->queueModeValue = $value;
        }
    }

    public bool $keepOriginalImageFormat {
        get => $this->keepOriginalImageFormatValue;
        set {
            $this->keepOriginalImageFormatValue = $value;
        }
    }

    public bool $allowAnimated {
        get => $this->allowAnimatedValue;
        set {
            $this->allowAnimatedValue = $value;
        }
    }

    public bool $generateResponsiveImages {
        get => $this->generateResponsiveImagesValue;
        set {
            $this->generateResponsiveImagesValue = $value;
        }
    }

    public bool $cacheOnly {
        get => $this->cacheOnlyValue;
        set {
            $this->cacheOnlyValue = $value;
        }
    }

    public ?string $background {
        get => $this->backgroundValue;
        set {
            $this->backgroundValue = $value;
        }
    }

    public string $position {
        get => $this->positionValue;
        set {
            $this->positionValue = $value;
        }
    }

    /** @var list<array{method: string, args: array<int, mixed>}> */
    public array $manipulationPipeline {
        get => $this->manipulationPipelineValue;
        set {
            $this->manipulationPipelineValue = $value;
        }
    }

    private ?int $widthValue = null;

    private ?int $heightValue = null;

    private Fit $fitValue = Fit::Contain;

    private bool $fitExplicitValue = false;

    private ImageFormat $formatValue = ImageFormat::Webp;

    private int $qualityValue = 80;

    /** @var array<int, string> */
    private array $performOnCollectionsValue = [];

    private bool $nonQueuedValue = false;

    private bool $deferredValue = false;

    private string $queueModeValue = 'default';

    private bool $keepOriginalImageFormatValue = false;

    private bool $allowAnimatedValue = false;

    private bool $generateResponsiveImagesValue = false;

    /**
     * Whether this conversion is regenerable cache (on-demand modifiers) and
     * must not be recorded on the media row.
     */
    private bool $cacheOnlyValue = false;

    private ?string $backgroundValue = null;

    private string $positionValue = 'center';

    /** @var list<array{method: string, args: array<int, mixed>}> */
    private array $manipulationPipelineValue = [];

    public function __construct(private string $nameValue) {}

    /**
     * Set the target width in pixels (at least 1).
     */
    public function width(int $width): self
    {
        throw_if($width < 1, InvalidArgumentException::class, 'Width must be at least 1.');

        $this->width = $width;

        return $this;
    }

    /**
     * Set the target height in pixels (at least 1).
     */
    public function height(int $height): self
    {
        throw_if($height < 1, InvalidArgumentException::class, 'Height must be at least 1.');

        $this->height = $height;

        return $this;
    }

    /**
     * Set how the image fits the target box (contain, cover, fill).
     */
    public function fit(string $fit): self
    {
        $this->fit = Fit::fromName($fit);
        $this->fitExplicit = true;

        return $this;
    }

    /**
     * Set the output format (webp, jpg, jpeg, png, avif, gif).
     */
    public function format(string $format): self
    {
        $this->format = ImageFormat::fromName($format);

        return $this;
    }

    /**
     * Effective output format for a source mime type.
     *
     * Keeps the source format when keepOriginalImageFormat is set,
     * otherwise uses the configured format.
     */
    public function outputFormat(string $mimeType): ImageFormat
    {
        if ($this->keepOriginalImageFormat) {
            return ImageFormat::fromMime($mimeType) ?? ImageFormat::Jpeg;
        }

        return $this->format;
    }

    public function outputExtension(string $mimeType): string
    {
        return $this->outputFormat($mimeType)->extension();
    }

    /**
     * Set the output quality (1-100).
     */
    public function quality(int $quality): self
    {
        throw_if($quality < 1 || $quality > 100, InvalidArgumentException::class, 'Quality must be between 1 and 100.');

        $this->quality = $quality;

        return $this;
    }

    /**
     * @param array<int, string>|string ...$collections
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

    /**
     * Always run this conversion on the queue.
     */
    public function queued(): self
    {
        $this->queueMode = 'queued';
        $this->nonQueued = false;
        $this->deferred = false;

        return $this;
    }

    /**
     * Run this conversion inline during the request.
     */
    public function nonQueued(): self
    {
        $this->queueMode = 'nonQueued';
        $this->nonQueued = true;
        $this->deferred = false;

        return $this;
    }

    /**
     * Run this conversion after the response is sent (no retry).
     */
    public function deferred(): self
    {
        $this->queueMode = 'deferred';
        $this->deferred = true;
        $this->nonQueued = false;

        return $this;
    }

    /**
     * Keep the source format instead of converting.
     */
    public function keepOriginalImageFormat(): self
    {
        $this->keepOriginalImageFormat = true;

        return $this;
    }

    /**
     * Allow processing every frame of animated sources.
     */
    public function allowAnimated(): self
    {
        $this->allowAnimated = true;

        return $this;
    }

    /**
     * Generate responsive siblings for this conversion.
     */
    public function withResponsiveImages(bool $generate = true): self
    {
        $this->generateResponsiveImages = $generate;

        return $this;
    }

    /**
     * Set the background color used by contain.
     */
    public function background(string $color): self
    {
        $normalized = ltrim(strtolower(trim($color)), '#');
        throw_unless(preg_match('/^([0-9a-f]{3}|[0-9a-f]{6})$/', $normalized) === 1, InvalidArgumentException::class, 'Background must be a hex color.');

        $this->background = $normalized;

        return $this;
    }

    /**
     * Set the alignment used by cover and contain.
     */
    public function position(string $position): self
    {
        $normalized = strtolower(trim($position));
        throw_unless(in_array($normalized, ['center', 'top', 'bottom', 'left', 'right', 'top-left', 'top-right', 'bottom-left', 'bottom-right'], true), InvalidArgumentException::class, 'Position must be a known alignment.');

        $this->position = $normalized;

        return $this;
    }

    /**
     * Sharpen the image.
     */
    public function sharpen(int $level = 10): self
    {
        $this->assertLevel($level, 'Sharpen');

        return $this->recordManipulation('sharpen', [$level]);
    }

    /**
     * Blur the image.
     */
    public function blur(int $level = 5): self
    {
        $this->assertLevel($level, 'Blur');

        return $this->recordManipulation('blur', [$level]);
    }

    /**
     * Convert the image to grayscale.
     */
    public function grayscale(): self
    {
        return $this->recordManipulation('grayscale', []);
    }

    /**
     * Adjust brightness (-100 to 100).
     */
    public function brightness(int $level): self
    {
        throw_if($level < -100 || $level > 100, InvalidArgumentException::class, 'Brightness must be between -100 and 100.');

        return $this->recordManipulation('brightness', [$level]);
    }

    /**
     * Adjust contrast (-100 to 100).
     */
    public function contrast(int $level): self
    {
        throw_if($level < -100 || $level > 100, InvalidArgumentException::class, 'Contrast must be between -100 and 100.');

        return $this->recordManipulation('contrast', [$level]);
    }

    /**
     * Adjust gamma (greater than 0).
     */
    public function gamma(float|int $gamma): self
    {
        throw_if($gamma <= 0, InvalidArgumentException::class, 'Gamma must be greater than 0.');

        return $this->recordManipulation('gamma', [(float) $gamma]);
    }

    /**
     * Pixelate with the given block size.
     */
    public function pixelate(int $size): self
    {
        throw_if($size < 1, InvalidArgumentException::class, 'Pixelate size must be at least 1.');

        return $this->recordManipulation('pixelate', [$size]);
    }

    /**
     * Apply a color tint.
     */
    public function tint(string $color): self
    {
        $normalized = ltrim(strtolower(trim($color)), '#');
        throw_unless(preg_match('/^([0-9a-f]{3}|[0-9a-f]{6})$/', $normalized) === 1, InvalidArgumentException::class, 'Tint must be a hex color.');

        return $this->recordManipulation('tint', [$normalized]);
    }

    /**
     * Invert the colors.
     */
    public function invert(): self
    {
        return $this->recordManipulation('invert', []);
    }

    /**
     * Apply a sepia tone.
     */
    public function sepia(): self
    {
        return $this->recordManipulation('sepia', []);
    }

    /**
     * Rotate clockwise by the given degrees.
     */
    public function rotate(float|int $angle): self
    {
        return $this->recordManipulation('rotate', [(float) $angle]);
    }

    /**
     * Mirror vertically (IPX flip).
     */
    public function flip(): self
    {
        return $this->recordManipulation('flip', []);
    }

    /**
     * Mirror horizontally (IPX flop).
     */
    public function flop(): self
    {
        return $this->recordManipulation('flop', []);
    }

    /**
     * Crop a region of the image.
     */
    public function crop(int $width, int $height, int $x = 0, int $y = 0): self
    {
        throw_if($width < 1 || $height < 1, InvalidArgumentException::class, 'Crop dimensions must be at least 1.');
        throw_if($x < 0 || $y < 0, InvalidArgumentException::class, 'Crop offsets must not be negative.');

        return $this->recordManipulation('crop', [$width, $height, $x, $y]);
    }

    /**
     * Trim the uniform border of the image.
     */
    public function trim(int $tolerance = 0): self
    {
        throw_if($tolerance < 0 || $tolerance > 100, InvalidArgumentException::class, 'Trim tolerance must be between 0 and 100.');

        return $this->recordManipulation('trim', [$tolerance]);
    }

    /**
     * Parse on-the-fly modifiers string into a conversion instance.
     *
     * Supports the IPX style w_320,f_webp,q_80. Slash-style modifiers
     * (s/320/f/webp) are rejected.
     */
    public static function fromModifiers(string $modifiers, string $name = 'modifier'): self
    {
        return self::fromParsed(ConversionModifierParser::parse($modifiers), $name);
    }

    /**
     * Build a conversion from an already parsed modifiers array.
     *
     * Callers that need both the parsed array (cache keys, derived paths) and
     * the definition should parse once and use this method, instead of
     * parsing again through fromModifiers().
     *
     * @param array{w?: int, h?: int, s?: string, f?: string, q?: int, fit?: string, format?: string, width?: int, height?: int, rotate?: float, flip?: bool, flop?: bool, grayscale?: bool, blur?: int, sharpen?: int, gamma?: float, tint?: string, negate?: bool, brightness?: int, contrast?: int, trim?: int, extract?: string, pos?: string, background?: string} $parsed
     */
    public static function fromParsed(array $parsed, string $name = 'modifier'): self
    {
        $instance = new self($name);
        // Parsed modifiers describe the on-demand derived cache, never an
        // eager conversion, so the media row must not record their outcome.
        $instance->cacheOnly = true;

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
     * @param array<string, mixed> $modifiers
     */
    public static function toCacheKey(array $modifiers, string $version): string
    {
        ksort($modifiers);

        return hash('xxh128', $version.'|'.json_encode($modifiers));
    }

    /**
     * Build the file name for a derived on-demand conversion.
     *
     * The storage directory is owned by the Media model, so callers compose
     * the final path with getDerivedConversionsDirectory().
     *
     * @param array<string, mixed> $modifiers
     */
    public static function derivedFileName(array $modifiers, string $cacheKey, string $format): string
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

        return $readable.'-'.substr($cacheKey, 0, 8).'.'.$extension;
    }

    /**
     * @param array<int, mixed> $args
     */
    private function recordManipulation(string $method, array $args): self
    {
        // Hooked properties reject indirect modification, so the pipeline is
        // read, appended, and written back as a whole.
        $pipeline = $this->manipulationPipeline;
        $pipeline[] = ['method' => $method, 'args' => $args];
        $this->manipulationPipeline = $pipeline;

        return $this;
    }

    private function assertLevel(int $level, string $name): void
    {
        throw_if($level < 0 || $level > 100, InvalidArgumentException::class, "{$name} level must be between 0 and 100.");
    }
}
