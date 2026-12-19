<?php

declare(strict_types=1);

namespace Modules\Media\Contracts;

use Closure;

/**
 * Stable cross-module surface of a registered media collection.
 *
 * Other modules configure collections through HasMedia and receive this
 * interface, so the concrete MediaCollection stays internal.
 */
interface MediaCollectionDefinition
{
    public string $name { get; }

    public bool $singleFile { get; }

    public ?int $collectionSizeLimit { get; }

    /** @var array<int, string> */
    public array $acceptsMimeTypes { get; }

    /** @var array<int, string> */
    public array $acceptsExtensions { get; }

    public ?string $fallbackUrl { get; }

    public ?string $fallbackPath { get; }

    /** @var array<string, string> */
    public array $fallbackUrls { get; }

    /** @var array<string, string> */
    public array $fallbackPaths { get; }

    public ?string $visibility { get; }

    public ?string $disk { get; }

    public ?string $conversionsDisk { get; }

    public bool $generateResponsiveImages { get; }

    public function singleFile(): self;

    public function onlyKeepLatest(int $limit): self;

    public function visibility(string $visibility): self;

    /**
     * @param  array<int, string>  $mimeTypes
     */
    public function acceptsMimeTypes(array $mimeTypes): self;

    /**
     * @param  array<int, string>  $extensions
     */
    public function acceptsExtensions(array $extensions): self;

    public function acceptsFile(callable $callback): self;

    public function withResponsiveImages(bool $generate = true): self;

    public function withResponsiveImagesIf(callable|bool $condition): self;

    public function useDisk(string $disk): self;

    public function storeConversionsOnDisk(string $disk): self;

    public function registerMediaConversions(Closure $callback): self;

    public function useFallbackUrl(string $url, ?string $conversion = null): self;

    public function useFallbackPath(string $path, ?string $conversion = null): self;
}
