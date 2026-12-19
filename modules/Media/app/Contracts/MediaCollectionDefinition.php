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
