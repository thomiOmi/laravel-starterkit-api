<?php

declare(strict_types=1);

namespace Modules\Media\Contracts;

/**
 * Stable cross-module surface of a registered conversion definition.
 *
 * Other modules configure conversions through HasMedia and receive this
 * interface, so the concrete Conversion stays internal. The hook properties
 * expose the definition state for reading. The generation engine currently
 * runs only concrete Conversion instances and rejects other implementations
 * with an exception naming the conversion.
 */
interface ConversionDefinition
{
    public string $name { get; }

    public ?int $width { get; }

    public ?int $height { get; }

    public int $quality { get; }

    /** @var array<int, string> */
    public array $performOnCollections { get; }

    public bool $nonQueued { get; }

    public bool $deferred { get; }

    public string $queueMode { get; }

    public bool $keepOriginalImageFormat { get; }

    public bool $allowAnimated { get; }

    public bool $generateResponsiveImages { get; }

    public bool $cacheOnly { get; }

    public ?string $background { get; }

    public string $position { get; }

    /** @var list<array{method: string, args: array<int, mixed>}> */
    public array $manipulationPipeline { get; }

    public function width(int $width): self;

    public function height(int $height): self;

    public function fit(string $fit): self;

    public function format(string $format): self;

    public function outputExtension(string $mimeType): string;

    public function quality(int $quality): self;

    /**
     * @param  array<int, string>|string  ...$collections
     */
    public function performOnCollections(array|string ...$collections): self;

    public function queued(): self;

    public function nonQueued(): self;

    public function deferred(): self;

    public function keepOriginalImageFormat(): self;

    public function allowAnimated(): self;

    public function withResponsiveImages(bool $generate = true): self;

    public function background(string $color): self;

    public function position(string $position): self;

    public function sharpen(int $level = 10): self;

    public function blur(int $level = 5): self;

    public function grayscale(): self;

    public function brightness(int $level): self;

    public function contrast(int $level): self;

    public function gamma(float|int $gamma): self;

    public function pixelate(int $size): self;

    public function tint(string $color): self;

    public function invert(): self;

    public function sepia(): self;

    public function rotate(float|int $angle): self;

    public function flip(): self;

    public function flop(): self;

    public function crop(int $width, int $height, int $x = 0, int $y = 0): self;

    public function trim(int $tolerance = 0): self;
}
