<?php

declare(strict_types=1);

namespace Modules\Media\Contracts;

/**
 * Read-only view of a media item for the models that own media.
 *
 * Owners receive it from the media relation instead of the internal model.
 * Members are added only when an owner needs them.
 */
interface MediaItem
{
    /**
     * Get the URL of the media or of one of its conversions.
     *
     * @param string|null $conversion Conversion name or null for the original.
     *
     * @return string|null Public URL or null for private or missing files.
     */
    public function getUrl(?string $conversion = null): ?string;

    /**
     * Get the stored path of the media or of one of its conversions.
     *
     * @param string|null $conversion Conversion name or null for the original.
     *
     * @return string|null Storage-relative path or null when it cannot be resolved.
     */
    public function getPath(?string $conversion = null): ?string;

    /**
     * Get a temporary signed URL for streaming the media.
     *
     * @param int|null $ttlMinutes Lifetime in minutes or null for the config default.
     * @param string   $conversion Conversion name or empty string for the original.
     *
     * @return string The signed URL.
     */
    public function signedUrl(?int $ttlMinutes = null, string $conversion = ''): string;

    /**
     * Whether the named conversion has been generated successfully.
     *
     * @param string $name Conversion name.
     *
     * @return bool True only when the generated flag for the name is set.
     */
    public function hasGeneratedConversion(string $name): bool;

    /**
     * Oriented pixel width recorded in metadata at upload, if known.
     *
     * @return int|null Pixel width or null when unknown.
     */
    public function width(): ?int;

    /**
     * Oriented pixel height recorded in metadata at upload, if known.
     *
     * @return int|null Pixel height or null when unknown.
     */
    public function height(): ?int;

    /**
     * Read a custom property with a default.
     *
     * @param string $name    Custom property name.
     * @param mixed  $default Value returned when the property is missing.
     *
     * @return mixed The property value or the default.
     */
    public function getCustomProperty(string $name, mixed $default = null): mixed;
}
