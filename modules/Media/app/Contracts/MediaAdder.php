<?php

declare(strict_types=1);

namespace Modules\Media\Contracts;

use Modules\Media\Models\Media;

/**
 * Stable cross-module surface of the fluent media adder.
 *
 * Other modules receive this interface from HasMedia, so the concrete
 * FileAdder may move or change internally without breaking them.
 */
interface MediaAdder
{
    public function markSourcePathForDeletion(string $path): self;

    public function markOwnedTempPath(string $path): self;

    public function markDiskSource(string $disk, string $key): self;

    public function usingName(string $name): self;

    public function usingFileName(string $fileName): self;

    /**
     * @param  array<string, mixed>  $properties
     */
    public function withProperties(array $properties): self;

    /**
     * @param  array<string, mixed>  $properties
     */
    public function withCustomProperties(array $properties): self;

    /**
     * @param  array<string, mixed>  $manipulations
     */
    public function withManipulations(array $manipulations): self;

    public function preservingOriginal(bool $preserveOriginal = true): self;

    public function sanitizingFileName(callable $callback): self;

    public function withDisk(string $disk): self;

    public function storingConversionsOnDisk(string $disk): self;

    public function withResponsiveImages(bool $generate = true): self;

    public function setOrder(?int $order): self;

    public function onQueue(?string $queue = null): self;

    public function withResponsiveImagesIf(bool|callable $condition): self;

    /**
     * @param  array<string, string>  $headers
     */
    public function addCustomHeaders(array $headers): self;

    public function copyingConversionsFrom(Media $media): self;

    public function toMediaCollection(string $collection = 'default', ?string $disk = null): Media;
}
