<?php

declare(strict_types=1);

namespace Modules\Media\Contracts;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Http\UploadedFile;
use Modules\Media\MediaCollections\FileAdder;
use Modules\Media\MediaCollections\MediaCollection;
use Modules\Media\Models\Collections\MediaCollection as MediaCollectionResult;
use Modules\Media\Models\Media;
use Modules\Media\Support\Conversions\Conversion;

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
     */
    public function registerMediaConversions(?Media $media = null): void;

    /**
     * Whether conversion definitions should be built from the persisted owner
     * instance (so they can read model attributes) instead of an empty one.
     */
    public function usesModelInstanceForMediaConversions(): bool;

    /** Register (or start defining) a media collection and return its definition. */
    public function addMediaCollection(string $name): MediaCollection;

    /** Register a named conversion for the model and return its definition. */
    public function addMediaConversion(string $name): Conversion;

    /** Get a registered collection definition by name. */
    public function getMediaCollection(string $name): ?MediaCollection;

    /**
     * @return array<string, MediaCollection>
     */
    public function getRegisteredMediaCollections(): array;

    /**
     * @return array<string, Conversion>
     */
    public function getMediaConversions(?Media $media = null): array;

    /** Determine whether the model has media in the given collection ('*' checks all). */
    /**
     * @param  array<string, mixed>|callable(Media): bool  $filters
     */
    public function hasMedia(string $collection = 'default', array|callable $filters = []): bool;

    /**
     * Start a fluent media attachment for the model.
     *
     * A string is treated as a local filesystem path: the source file is
     * moved (deleted after a successful store) unless preservingOriginal()
     * is chained on the adder.
     */
    public function addMedia(string|UploadedFile $file): FileAdder;

    /**
     * Start a fluent attachment from a file already on a storage disk.
     *
     * The source file is deleted after a successful store unless
     * preservingOriginal() is chained on the adder.
     */
    public function addMediaFromDisk(string $key, ?string $disk = null): FileAdder;

    /**
     * Start a fluent attachment from a base64-encoded string (data URIs accepted).
     *
     * @param  string|array<int, string>  ...$allowedMimeTypes  When given, the decoded file must match one of them.
     */
    public function addMediaFromBase64(string $data, string|array ...$allowedMimeTypes): FileAdder;

    /**
     * Start a fluent attachment from an open stream resource.
     *
     * @param  mixed  $stream  A readable PHP stream resource.
     */
    public function addMediaFromStream(mixed $stream, ?string $filename = null): FileAdder;

    /**
     * Shortcut for addMedia($file)->preservingOriginal().
     */
    public function copyMedia(string|UploadedFile $file): FileAdder;

    /**
     * @param  array<int, string>  $exceptIds
     */
    public function clearMediaCollectionExcept(string $collection, array $exceptIds): int;

    /** Get the first media URL, falling back to the collection fallback when empty. */
    public function getFirstMediaUrl(string $collection = 'default', string $conversion = ''): ?string;

    /** Get the media URL when present, otherwise the collection fallback URL. */
    public function getFallbackMediaUrl(string $collection, string $conversion = ''): ?string;

    /** Get the media path when present, otherwise the collection fallback path. */
    public function getFallbackMediaPath(string $collection, string $conversion = ''): ?string;

    /** Attach the uploaded file stored under the given request key. */
    public function addMediaFromRequest(string $key): FileAdder;

    /**
     * @param  array<int, string>  $keys
     * @return array<int, FileAdder>
     */
    public function addMultipleMediaFromRequest(array $keys): array;

    /**
     * @param  array<int, string>|null  $keys
     * @return array<int, FileAdder>
     */
    public function addAllMediaFromRequest(?array $keys = null): array;

    /**
     * @param  array<string, string>  $headers
     */
    public function addMediaFromUrl(string $url, ?string $filename = null, array $headers = []): FileAdder;

    /** Attach raw string content (default file name text.txt). */
    public function addMediaFromString(string $content, ?string $filename = null): FileAdder;

    /**
     * @param  array<string, mixed>|callable(Media): bool  $filters
     */
    public function getMedia(string $collection = 'default', array|callable $filters = []): MediaCollectionResult;

    /**
     * @param  array<string, mixed>|callable(Media): bool  $filters
     */
    public function getFirstMedia(string $collection = 'default', array|callable $filters = []): ?Media;

    /**
     * @param  array<string, mixed>|callable(Media): bool  $filters
     */
    public function getLastMedia(string $collection = 'default', array|callable $filters = []): ?Media;

    /** Get the stored path of the first media item (or a conversion). */
    public function getFirstMediaPath(string $collection = 'default', string $conversion = ''): ?string;

    /** Get the stored path of the last media item (or a conversion). */
    public function getLastMediaPath(string $collection = 'default', string $conversion = ''): ?string;

    /** Get the URL of the last media item (or a conversion). */
    public function getLastMediaUrl(string $collection = 'default', string $conversion = ''): ?string;

    /** Get a signed URL for the first media item, valid for the given minutes. */
    public function getFirstMediaSignedUrl(string $collection = 'default', ?int $ttlMinutes = null): ?string;

    /**
     * Eager-load the media relation, optionally restricted to one collection ('*' for all).
     */
    public function loadMedia(string $collection = 'default'): static;

    /**
     * Delete the model while keeping its media records and files untouched.
     */
    public function deletePreservingMedia(): bool;

    /**
     * Queue an attachment made while the model is not saved yet.
     *
     * @internal Called by FileAdder; not part of the public media API.
     */
    public function queuePendingMedia(FileAdder $adder, string $collection, ?string $disk): void;

    /**
     * Complete queued attachments of an unsaved model once it is saved.
     *
     * @internal Called by the trait's saved hook; not part of the public media API.
     */
    public function flushPendingMedia(): void;

    /**
     * Clean up owned media after the model was deleted.
     *
     * @internal Called by the trait's deleted hook; not part of the public media API.
     */
    public function handleMediaAfterModelDeleted(): void;

    /**
     * Clean up owned media after the model was force-deleted.
     *
     * @internal Called by the trait's forceDeleted listener; not part of the public media API.
     */
    public function handleMediaAfterModelForceDeleted(): void;

    /** Delete all media in a collection and return the deleted count. */
    public function clearMediaCollection(string $collection = 'default'): int;

    /**
     * @param  array<int, string>  $orderedIds
     */
    public function reorderMedia(string $collection, array $orderedIds): void;
}
