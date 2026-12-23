<?php

declare(strict_types=1);

namespace Modules\Media\Concerns;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Arr;
use Modules\Media\Models\Media;

/**
 * Resolves media items, URLs, and paths for a media-owning model.
 */
trait ResolvesMedia
{
    /**
     * Get all media for the given collection, optionally filtered.
     *
     * An array filter matches custom properties (nested keys use dot
     * notation). A callable receives each media item. Array filters with a
     * dot-free key and a string value are also pushed into the query, while
     * the exact PHP comparison stays the final word.
     *
     * @param string                                     $collection Collection name or star for every collection.
     * @param array<string, mixed>|callable(Media): bool $filters    Optional property filters or callback.
     *
     * @return Collection<int, Media> Ordered media items in the collection.
     */
    public function getMedia(string $collection = 'default', array|callable $filters = []): Collection
    {
        $query = $this->mediaQuery($collection)->ordered();
        $baseQuery = $query->getQuery()->toBase();

        foreach ($this->jsonPrefilters($filters) as $property => $value) {
            // The query grammar renders the JSON selector per database, so
            // the filter stays portable across MySQL, SQLite, and PostgreSQL.
            $baseQuery->where('custom_properties->'.$property, $value);
        }

        $media = $query->get();

        if ($filters === []) {
            return $media;
        }

        $callback = is_array($filters)
            ? static function (Media $item) use ($filters): bool {
                $properties = is_array($item->custom_properties) ? $item->custom_properties : [];

                return array_all($filters, static fn (mixed $value, int|string $property): bool => Arr::has($properties, (string) $property) && Arr::get($properties, (string) $property) === $value);
            }
        : $filters;

        return $media->filter($callback);
    }

    /**
     * @param string                                     $collection Collection name or star for every collection.
     * @param array<string, mixed>|callable(Media): bool $filters    Optional property filters or callback.
     *
     * @return Media|null The first matching media item.
     */
    public function getFirstMedia(string $collection = 'default', array|callable $filters = []): ?Media
    {
        if ($filters === []) {
            return $this->mediaQuery($collection)->ordered()->first();
        }

        return $this->getMedia($collection, $filters)->first();
    }

    /**
     * @param string                                     $collection Collection name or star for every collection.
     * @param array<string, mixed>|callable(Media): bool $filters    Optional property filters or callback.
     *
     * @return Media|null The last matching media item.
     */
    public function getLastMedia(string $collection = 'default', array|callable $filters = []): ?Media
    {
        if ($filters === []) {
            return $this->mediaQuery($collection)->ordered()->reorder('order_column', 'desc')->latest()->first();
        }

        return $this->getMedia($collection, $filters)->last();
    }

    /**
     * URL of the first media item in a collection.
     *
     * Falls back to the collection fallback URL when the collection is empty.
     *
     * @param string $collection Collection name.
     * @param string $conversion Conversion name or empty string for the original.
     *
     * @return string|null The URL or null for private media.
     */
    public function getFirstMediaUrl(string $collection = 'default', string $conversion = ''): ?string
    {
        return $this->mediaItemUrl($this->getFirstMedia($collection), $collection, $conversion);
    }

    /**
     * URL of the last media item in a collection.
     *
     * Falls back to the collection fallback URL when the collection is empty.
     *
     * @param string $collection Collection name.
     * @param string $conversion Conversion name or empty string for the original.
     *
     * @return string|null The URL or null for private media.
     */
    public function getLastMediaUrl(string $collection = 'default', string $conversion = ''): ?string
    {
        return $this->mediaItemUrl($this->getLastMedia($collection), $collection, $conversion);
    }

    /**
     * Eager load the media relation for later access.
     *
     * @param string $collection Collection name or star for every collection.
     *
     * @return static This model instance.
     */
    public function loadMedia(string $collection = 'default'): static
    {
        $this->load([
            'media' => function (MorphMany $query) use ($collection): void {
                if ($collection !== '*') {
                    $query->where('collection_name', $collection);
                }

                $query->ordered();
            },
        ]);

        return $this;
    }

    /**
     * Signed URL for the first media item in a collection.
     *
     * @param string   $collection Collection name.
     * @param int|null $ttlMinutes Lifetime in minutes or null for the media default.
     *
     * @return string|null Signed URL or null when the collection is empty.
     */
    public function getFirstMediaSignedUrl(string $collection = 'default', ?int $ttlMinutes = null): ?string
    {
        return $this->getFirstMedia($collection)?->signedUrl($ttlMinutes);
    }

    /**
     * Stored path of the first media item in a collection.
     *
     * Falls back to the collection fallback path when the collection is empty.
     *
     * @param string $collection Collection name.
     * @param string $conversion Conversion name or empty string for the original.
     *
     * @return string|null The path or null when it cannot be resolved.
     */
    public function getFirstMediaPath(string $collection = 'default', string $conversion = ''): ?string
    {
        return $this->mediaItemPath($this->getFirstMedia($collection), $collection, $conversion);
    }

    /**
     * Stored path of the last media item in a collection.
     *
     * Falls back to the collection fallback path when the collection is empty.
     *
     * @param string $collection Collection name.
     * @param string $conversion Conversion name or empty string for the original.
     *
     * @return string|null The path or null when it cannot be resolved.
     */
    public function getLastMediaPath(string $collection = 'default', string $conversion = ''): ?string
    {
        return $this->mediaItemPath($this->getLastMedia($collection), $collection, $conversion);
    }

    /**
     * @param string                                     $collection Collection name or star for every collection.
     * @param array<string, mixed>|callable(Media): bool $filters    Optional property filters or callback.
     *
     * @return bool True when at least one media item matches.
     */
    public function hasMedia(string $collection = 'default', array|callable $filters = []): bool
    {
        if ($filters === []) {
            return $this->mediaQuery($collection)->exists();
        }

        return $this->getMedia($collection, $filters)->isNotEmpty();
    }

    /**
     * URL of the first media item or the collection fallback URL.
     *
     * @param string $collection Collection name.
     * @param string $conversion Conversion name or empty string for the original.
     *
     * @return string|null The URL or null when no value exists.
     */
    public function getFallbackMediaUrl(string $collection, string $conversion = ''): ?string
    {
        return $this->fallbackMediaValue($collection, $conversion, false);
    }

    /**
     * Path of the first media item or the collection fallback path.
     *
     * @param string $collection Collection name.
     * @param string $conversion Conversion name or empty string for the original.
     *
     * @return string|null The path or null when no value exists.
     */
    public function getFallbackMediaPath(string $collection, string $conversion = ''): ?string
    {
        return $this->fallbackMediaValue($collection, $conversion, true);
    }

    /**
     * Media relation restricted to one collection.
     *
     * @param string $collection Collection name or star for every collection.
     *
     * @return MorphMany<Media, Model> The restricted relation query.
     */
    private function mediaQuery(string $collection): MorphMany
    {
        $query = $this->media();

        if ($collection !== '*') {
            $query->where('collection_name', $collection);
        }

        return $query;
    }

    /**
     * URL of one media item.
     *
     * The collection fallback applies only when the item is missing, not when
     * the item exists but has no URL (private media).
     */
    private function mediaItemUrl(?Media $media, string $collection, string $conversion): ?string
    {
        if (! $media instanceof Media) {
            return $this->getFallbackMediaUrl($collection, $conversion);
        }

        return $conversion !== '' ? $media->getUrl($conversion) : $media->getUrl();
    }

    /**
     * Stored path of one media item.
     *
     * The collection fallback applies only when the item is missing.
     */
    private function mediaItemPath(?Media $media, string $collection, string $conversion): ?string
    {
        if (! $media instanceof Media) {
            return $this->getFallbackMediaPath($collection, $conversion);
        }

        return $conversion !== '' ? $media->getPath($conversion) : $media->getPath();
    }

    /**
     * First media value or the collection fallback value.
     *
     * The per-conversion fallback wins over the default fallback.
     * Both values come from the collection definition properties.
     */
    private function fallbackMediaValue(string $collection, string $conversion, bool $wantPath): ?string
    {
        $media = $this->getFirstMedia($collection);

        if ($media !== null) {
            return $wantPath
                ? ($conversion !== '' ? $media->getPath($conversion) : $media->getPath())
                : ($conversion !== '' ? $media->getUrl($conversion) : $media->getUrl());
        }

        if (! $this instanceof Model) {
            return null;
        }

        $collectionDef = $this->getMediaCollection($collection);

        if ($collectionDef === null) {
            return null;
        }

        $values = $wantPath ? $collectionDef->fallbackPaths : $collectionDef->fallbackUrls;
        $singleValue = $wantPath ? $collectionDef->fallbackPath : $collectionDef->fallbackUrl;

        return $values[$conversion] ?? $values[''] ?? $singleValue;
    }
}
