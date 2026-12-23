<?php

declare(strict_types=1);

namespace Modules\Media\Contracts;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Http\UploadedFile;
use InvalidArgumentException;
use Modules\Media\Models\Media;

/**
 * Contract for models that own media.
 *
 * @mixin Model
 *
 * @phpstan-require-extends Model
 */
interface HasMedia
{
    /**
     * Get the media owned by the model.
     *
     * @return MorphMany<Media, Model>
     */
    public function media(): MorphMany;

    /**
     * Register the media collections for the model.
     * Override in the model to define singleFile, accepts, etc.
     */
    public function registerMediaCollections(): void;

    /**
     * Register the media conversions for the model.
     *
     * @param Media|null $media Media item the definitions are built for.
     */
    public function registerMediaConversions(?Media $media = null): void;

    /**
     * Whether conversion definitions should be built from the persisted owner
     * instance (so they can read model attributes) instead of an empty one.
     *
     * @return bool True when definitions use the persisted owner instance.
     */
    public function usesModelInstanceForMediaConversions(): bool;

    /**
     * Register a media collection and return its definition.
     *
     * @param string $name Collection name.
     *
     * @return MediaCollectionDefinition The collection definition.
     */
    public function addMediaCollection(string $name): MediaCollectionDefinition;

    /**
     * Register a named conversion for the model and return its definition.
     *
     * @param string $name Conversion name.
     *
     * @return ConversionDefinition The conversion definition.
     */
    public function addMediaConversion(string $name): ConversionDefinition;

    /**
     * Get a registered collection definition by name.
     *
     * @param string $name Collection name.
     *
     * @return MediaCollectionDefinition|null The definition or null when not registered.
     */
    public function getMediaCollection(string $name): ?MediaCollectionDefinition;

    /**
     * All registered collection definitions by name.
     *
     * @return array<string, MediaCollectionDefinition>
     */
    public function getRegisteredMediaCollections(): array;

    /**
     * All registered conversion definitions by name.
     *
     * @param Media|null $media Media item the definitions are built for.
     *
     * @return array<string, ConversionDefinition>
     */
    public function getMediaConversions(?Media $media = null): array;

    /**
     * Determine whether the model has media in the given collection.
     *
     * The star name checks every collection.
     *
     * @param string                                     $collection Collection name or star for every collection.
     * @param array<string, mixed>|callable(Media): bool $filters    Optional property filters or callback.
     *
     * @return bool True when at least one media item matches.
     */
    public function hasMedia(string $collection = 'default', array|callable $filters = []): bool;

    /**
     * Start a fluent media attachment for the model.
     *
     * A string is treated as a local filesystem path: the source file is
     * moved (deleted after a successful store) unless preservingOriginal()
     * is chained on the adder.
     *
     * @param string|UploadedFile $file Uploaded file or local filesystem path.
     *
     * @throws InvalidArgumentException When a string path does not exist.
     *
     * @return MediaAdder The fluent adder for this attachment.
     */
    public function addMedia(string|UploadedFile $file): MediaAdder;

    /**
     * Start a fluent attachment from a file already on a storage disk.
     *
     * The source file is deleted after a successful store unless
     * preservingOriginal() is chained on the adder.
     *
     * @param string      $key  File path on the disk.
     * @param string|null $disk Disk name or null for the default disk.
     *
     * @throws InvalidArgumentException When the key is not found on the disk.
     *
     * @return MediaAdder The fluent adder for this attachment.
     */
    public function addMediaFromDisk(string $key, ?string $disk = null): MediaAdder;

    /**
     * Start a fluent attachment from a base64-encoded string (data URIs accepted).
     *
     * @param string                    $data                Base64 payload or data URI.
     * @param string|array<int, string> ...$allowedMimeTypes When given, the decoded file must match one of them.
     *
     * @throws InvalidArgumentException When the data is invalid or the mime type is not allowed.
     *
     * @return MediaAdder The fluent adder for this attachment.
     */
    public function addMediaFromBase64(string $data, string|array ...$allowedMimeTypes): MediaAdder;

    /**
     * Start a fluent attachment from an open stream resource.
     *
     * @param mixed       $stream   A readable PHP stream resource.
     * @param string|null $filename Stored file name or null for the default.
     *
     * @throws InvalidArgumentException When the value is not an open stream.
     *
     * @return MediaAdder The fluent adder for this attachment.
     */
    public function addMediaFromStream(mixed $stream, ?string $filename = null): MediaAdder;

    /**
     * Start an attachment that keeps the source file.
     *
     * This is a shortcut for addMedia followed by preservingOriginal.
     *
     * @param string|UploadedFile $file Uploaded file or local filesystem path.
     *
     * @throws InvalidArgumentException When a string path does not exist.
     *
     * @return MediaAdder The fluent adder for this attachment.
     */
    public function copyMedia(string|UploadedFile $file): MediaAdder;

    /**
     * Delete every media item in a collection except the given ids.
     *
     * @param string             $collection Collection name.
     * @param array<int, string> $exceptIds  Media ids to keep.
     *
     * @return int Number of deleted media items.
     */
    public function clearMediaCollectionExcept(string $collection, array $exceptIds): int;

    /**
     * Get the first media URL in a collection.
     *
     * Falls back to the collection fallback when empty.
     *
     * @param string $collection Collection name.
     * @param string $conversion Conversion name or empty string for the original.
     *
     * @return string|null The URL or null for private media.
     */
    public function getFirstMediaUrl(string $collection = 'default', string $conversion = ''): ?string;

    /**
     * Get the first media URL or the collection fallback URL.
     *
     * @param string $collection Collection name.
     * @param string $conversion Conversion name or empty string for the original.
     *
     * @return string|null The URL or null when no value exists.
     */
    public function getFallbackMediaUrl(string $collection, string $conversion = ''): ?string;

    /**
     * Get the first media path or the collection fallback path.
     *
     * @param string $collection Collection name.
     * @param string $conversion Conversion name or empty string for the original.
     *
     * @return string|null The path or null when no value exists.
     */
    public function getFallbackMediaPath(string $collection, string $conversion = ''): ?string;

    /**
     * Attach the uploaded file stored under the given request key.
     *
     * @param string $key Request file key.
     *
     * @throws InvalidArgumentException When no file exists for the key.
     *
     * @return MediaAdder The fluent adder for this attachment.
     */
    public function addMediaFromRequest(string $key): MediaAdder;

    /**
     * Attach the uploaded files stored under the given request keys.
     *
     * @param array<int, string> $keys Request file keys.
     *
     * @return array<int, MediaAdder> One adder per resolved file.
     */
    public function addMultipleMediaFromRequest(array $keys): array;

    /**
     * Attach uploaded files from the current request.
     *
     * A null key list attaches every uploaded file key.
     *
     * @param array<int, string>|null $keys Request file keys or null for all keys.
     *
     * @return array<int, MediaAdder> One adder per resolved file.
     */
    public function addAllMediaFromRequest(?array $keys = null): array;

    /**
     * Download a remote file and start a fluent attachment from it.
     *
     * @param string                $url      Remote file URL.
     * @param string|null           $filename Stored file name or null to keep the remote name.
     * @param array<string, string> $headers  Extra request headers.
     *
     * @throws InvalidArgumentException When the download fails.
     *
     * @return MediaAdder The fluent adder for this attachment.
     */
    public function addMediaFromUrl(string $url, ?string $filename = null, array $headers = []): MediaAdder;

    /**
     * Attach raw string content as a file.
     *
     * The default file name is text.txt.
     *
     * @param string      $content  Raw file content.
     * @param string|null $filename Stored file name or null for the default.
     *
     * @return MediaAdder The fluent adder for this attachment.
     */
    public function addMediaFromString(string $content, ?string $filename = null): MediaAdder;

    /**
     * Get all media for the given collection, optionally filtered.
     *
     * @param string                                     $collection Collection name or star for every collection.
     * @param array<string, mixed>|callable(Media): bool $filters    Optional property filters or callback.
     *
     * @return Collection<int, Media> Ordered media items in the collection.
     */
    public function getMedia(string $collection = 'default', array|callable $filters = []): Collection;

    /**
     * @param string                                     $collection Collection name or star for every collection.
     * @param array<string, mixed>|callable(Media): bool $filters    Optional property filters or callback.
     *
     * @return MediaItem|null The first matching media item.
     */
    public function getFirstMedia(string $collection = 'default', array|callable $filters = []): ?MediaItem;

    /**
     * @param string                                     $collection Collection name or star for every collection.
     * @param array<string, mixed>|callable(Media): bool $filters    Optional property filters or callback.
     *
     * @return MediaItem|null The last matching media item.
     */
    public function getLastMedia(string $collection = 'default', array|callable $filters = []): ?MediaItem;

    /**
     * Get the stored path of the first media item or a conversion.
     *
     * @param string $collection Collection name.
     * @param string $conversion Conversion name or empty string for the original.
     *
     * @return string|null The path or null when it cannot be resolved.
     */
    public function getFirstMediaPath(string $collection = 'default', string $conversion = ''): ?string;

    /**
     * Get the stored path of the last media item or a conversion.
     *
     * @param string $collection Collection name.
     * @param string $conversion Conversion name or empty string for the original.
     *
     * @return string|null The path or null when it cannot be resolved.
     */
    public function getLastMediaPath(string $collection = 'default', string $conversion = ''): ?string;

    /**
     * Get the URL of the last media item or a conversion.
     *
     * Falls back to the collection fallback when empty.
     *
     * @param string $collection Collection name.
     * @param string $conversion Conversion name or empty string for the original.
     *
     * @return string|null The URL or null for private media.
     */
    public function getLastMediaUrl(string $collection = 'default', string $conversion = ''): ?string;

    /**
     * Get a signed URL for the first media item.
     *
     * @param string   $collection Collection name.
     * @param int|null $ttlMinutes Lifetime in minutes or null for the media default.
     *
     * @return string|null Signed URL or null when the collection is empty.
     */
    public function getFirstMediaSignedUrl(string $collection = 'default', ?int $ttlMinutes = null): ?string;

    /**
     * Eager-load the media relation for later access.
     *
     * @param string $collection Collection name or star for every collection.
     *
     * @return static This model instance.
     */
    public function loadMedia(string $collection = 'default'): static;

    /**
     * Delete the model while keeping its media records and files untouched.
     *
     * @return bool True when the model was deleted.
     */
    public function deletePreservingMedia(): bool;

    /**
     * Delete all media in a collection.
     *
     * @param string $collection Collection name.
     *
     * @return int Number of deleted media items.
     */
    public function clearMediaCollection(string $collection = 'default'): int;

    /**
     * Reorder media within a collection.
     *
     * @param string             $collection Collection name.
     * @param array<int, string> $orderedIds Media ids in the new order.
     */
    public function reorderMedia(string $collection, array $orderedIds): void;
}
