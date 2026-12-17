<?php

declare(strict_types=1);

namespace Modules\Media\Services;

use Illuminate\Support\Facades\Storage;
use Modules\Media\Models\Media;

/**
 * Presentation values derived from a media's stored responsive entries:
 * srcset strings, responsive URLs, and tiny placeholders. Extracted from
 * the Media model so presentation logic lives outside the model's data
 * and lifecycle concerns; the model delegates to this service.
 */
final readonly class MediaPresentationService
{
    /**
     * Build a srcset attribute value from generated responsive images.
     *
     * Returns null for private media or when no responsive images exist for
     * the requested conversion (the original file when none is given).
     */
    public function srcset(Media $media, ?string $conversion = null): ?string
    {
        $urls = $this->responsiveUrls($media, $conversion);

        if ($urls === []) {
            return null;
        }

        $entries = [];

        foreach ($urls as $width => $url) {
            $entries[] = $url.' '.$width.'w';
        }

        return implode(', ', $entries);
    }

    /**
     * Responsive image URLs keyed by target width, for the original file or
     * for a named conversion.
     *
     * @return array<int, string>
     */
    public function responsiveUrls(Media $media, ?string $conversion = null): array
    {
        if (! $media->isPublic()) {
            return [];
        }

        $disk = Storage::disk($media->conversions_disk ?? $media->disk);
        $urls = [];

        foreach ($this->responsiveEntries($media, $conversion) as $width => $info) {
            $urls[$width] = $disk->url($info['path']);
        }

        return $urls;
    }

    /**
     * Tiny placeholder data URI for one conversion key ('original' by default).
     */
    public function placeholder(Media $media, ?string $conversion = null): ?string
    {
        $entries = $this->responsiveEntries($media, $conversion);
        $first = $entries === [] ? null : reset($entries);
        $placeholder = is_array($first) ? ($first['placeholder'] ?? null) : null;

        return is_string($placeholder) ? $placeholder : null;
    }

    /**
     * Dominant placeholder color for one conversion key ('original' by default).
     */
    public function placeholderColor(Media $media, ?string $conversion = null): ?string
    {
        $entries = $this->responsiveEntries($media, $conversion);
        $first = $entries === [] ? null : reset($entries);
        $color = is_array($first) ? ($first['color'] ?? null) : null;

        return is_string($color) ? $color : null;
    }

    /**
     * Responsive entries for one conversion key ('original' by default).
     *
     * @return array<int, array{path: string, size: int|null, placeholder?: string, color?: string}>
     */
    private function responsiveEntries(Media $media, ?string $conversion = null): array
    {
        $all = is_array($media->responsive_images) ? $media->responsive_images : [];
        $entries = $all[$conversion ?? 'original'] ?? null;

        if (! is_array($entries)) {
            return [];
        }

        $result = [];

        foreach ($entries as $width => $info) {
            if ($info['path'] !== '') {
                $result[(int) $width] = $info;
            }
        }

        ksort($result);

        return $result;
    }
}
