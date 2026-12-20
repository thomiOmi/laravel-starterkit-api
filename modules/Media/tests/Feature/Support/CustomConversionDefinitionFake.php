<?php

declare(strict_types=1);

namespace Modules\Media\Tests\Feature\Support;

use Modules\Media\Contracts\ConversionDefinition;
use Modules\Media\Enums\Fit;
use Modules\Media\Enums\ImageFormat;

/**
 * Conversion definition that implements the contract without the concrete class.
 *
 * Used to prove the engine rejects definitions it cannot generate instead of
 * dropping them silently.
 */
final class CustomConversionDefinitionFake implements ConversionDefinition
{
    public string $name { get => 'custom'; }

    public ?int $width { get => null; }

    public ?int $height { get => null; }

    public Fit $fit { get => Fit::Contain; }

    public bool $fitExplicit { get => false; }

    public ImageFormat $format { get => ImageFormat::Webp; }

    public int $quality { get => 80; }

    /** @var array<int, string> */
    public array $performOnCollections { get => []; }

    public bool $nonQueued { get => false; }

    public bool $deferred { get => false; }

    public string $queueMode { get => 'default'; }

    public bool $keepOriginalImageFormat { get => false; }

    public bool $allowAnimated { get => false; }

    public bool $generateResponsiveImages { get => false; }

    public bool $cacheOnly { get => false; }

    public ?string $background { get => null; }

    public string $position { get => 'center'; }

    /** @var list<array{method: string, args: array<int, mixed>}> */
    public array $manipulationPipeline { get => []; }

    public function width(int $width): self
    {
        return $this;
    }

    public function height(int $height): self
    {
        return $this;
    }

    public function fit(string $fit): self
    {
        return $this;
    }

    public function format(string $format): self
    {
        return $this;
    }

    public function outputFormat(string $mimeType): ImageFormat
    {
        return ImageFormat::Webp;
    }

    public function outputExtension(string $mimeType): string
    {
        return ImageFormat::Webp->extension();
    }

    public function quality(int $quality): self
    {
        return $this;
    }

    public function performOnCollections(array|string ...$collections): self
    {
        return $this;
    }

    public function queued(): self
    {
        return $this;
    }

    public function nonQueued(): self
    {
        return $this;
    }

    public function deferred(): self
    {
        return $this;
    }

    public function keepOriginalImageFormat(): self
    {
        return $this;
    }

    public function allowAnimated(): self
    {
        return $this;
    }

    public function withResponsiveImages(bool $generate = true): self
    {
        return $this;
    }

    public function background(string $color): self
    {
        return $this;
    }

    public function position(string $position): self
    {
        return $this;
    }

    public function sharpen(int $level = 10): self
    {
        return $this;
    }

    public function blur(int $level = 5): self
    {
        return $this;
    }

    public function grayscale(): self
    {
        return $this;
    }

    public function brightness(int $level): self
    {
        return $this;
    }

    public function contrast(int $level): self
    {
        return $this;
    }

    public function gamma(float|int $gamma): self
    {
        return $this;
    }

    public function pixelate(int $size): self
    {
        return $this;
    }

    public function tint(string $color): self
    {
        return $this;
    }

    public function invert(): self
    {
        return $this;
    }

    public function sepia(): self
    {
        return $this;
    }

    public function rotate(float|int $angle): self
    {
        return $this;
    }

    public function flip(): self
    {
        return $this;
    }

    public function flop(): self
    {
        return $this;
    }

    public function crop(int $width, int $height, int $x = 0, int $y = 0): self
    {
        return $this;
    }

    public function trim(int $tolerance = 0): self
    {
        return $this;
    }
}
