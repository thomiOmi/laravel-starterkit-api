<?php

declare(strict_types=1);

namespace Modules\Media\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use InvalidArgumentException;
use LogicException;
use Modules\Media\Actions\DeleteMediaAction;
use Modules\Media\Actions\ReorderMediaAction;
use Modules\Media\Contracts\HasMedia as HasMediaContract;
use Modules\Media\Events\CollectionHasBeenCleared;
use Modules\Media\MediaCollections\FileAdder;
use Modules\Media\MediaCollections\MediaCollection;
use Modules\Media\MediaCollections\MediaSourceFactory;
use Modules\Media\Models\Media;
use Modules\Media\Support\Conversions\Conversion;
use Modules\Media\Support\MediaManager;
use Throwable;

/**
 * Provides media relationship and helper methods for owning models.
 *
 * @mixin Model
 */
trait InteractsWithMedia
{
    /** @var list<array{adder: FileAdder, collection: string, disk: string|null}> */
    private array $pendingMedia = [];

    private bool $mediaPreservedOnDelete = false;

    /** @var array<string, MediaCollection> Definitions registered by the model. */
    private array $mediaCollections = [];

    /** @var array<string, Conversion> Conversions registered by the model. */
    private array $mediaConversions = [];

    /**
     * Get the media owned by the model.
     *
     * @return MorphMany<Media, Model>
     */
    public function media(): MorphMany
    {
        return $this->getModelForMedia()->morphMany(Media::class, 'model');
    }

    /**
     * Start a fluent media attachment for the model.
     *
     * @param string|UploadedFile $file Uploaded file or local filesystem path.
     *
     * @throws LogicException           When the trait is used outside a model.
     * @throws InvalidArgumentException When a string path does not exist.
     *
     * @return FileAdder The fluent adder for this attachment.
     */
    public function addMedia(string|UploadedFile $file): FileAdder
    {
        throw_unless($this instanceof Model, LogicException::class, 'InteractsWithMedia can only be used on Eloquent models.');

        if (is_string($file)) {
            throw_unless(is_file($file), InvalidArgumentException::class, "File not found at path {$file}.");

            return new FileAdder($this, $this->uploadedFileFromPath($file))
                ->markSourcePathForDeletion($file);
        }

        return new FileAdder($this, $file);
    }

    /**
     * Start a fluent attachment that keeps the source file.
     *
     * This is a shortcut for addMedia followed by preservingOriginal.
     *
     * @param string|UploadedFile $file Uploaded file or local filesystem path.
     *
     * @throws LogicException           When the trait is used outside a model.
     * @throws InvalidArgumentException When a string path does not exist.
     *
     * @return FileAdder The fluent adder for this attachment.
     */
    public function copyMedia(string|UploadedFile $file): FileAdder
    {
        return $this->addMedia($file)->preservingOriginal();
    }

    /**
     * Start a fluent attachment from a file already on a storage disk.
     *
     * The source file is deleted after a successful store unless
     * preservingOriginal is chained on the adder.
     *
     * @param string      $key  File path on the disk.
     * @param string|null $disk Disk name or null for the default disk.
     *
     * @throws InvalidArgumentException When the key is not found on the disk.
     *
     * @return FileAdder The fluent adder for this attachment.
     */
    public function addMediaFromDisk(string $key, ?string $disk = null): FileAdder
    {
        $diskName = $disk ?? (string) config('filesystems.default', 'local');

        return $this->mediaSourceFactory()->fromDisk($key, $diskName);
    }

    /**
     * Start a fluent attachment from base64 encoded data.
     *
     * @param string                    $data                Base64 payload or data URI.
     * @param string|array<int, string> ...$allowedMimeTypes Allowed mime types when given.
     *
     * @throws InvalidArgumentException When the data is invalid or the mime type is not allowed.
     *
     * @return FileAdder The fluent adder for this attachment.
     */
    public function addMediaFromBase64(string $data, string|array ...$allowedMimeTypes): FileAdder
    {
        return $this->mediaSourceFactory()->fromBase64($data, ...$allowedMimeTypes);
    }

    /**
     * Start a fluent attachment from an open stream resource.
     *
     * @param mixed       $stream   A readable PHP stream resource.
     * @param string|null $filename Stored file name or null for the default.
     *
     * @throws InvalidArgumentException When the value is not an open stream.
     *
     * @return FileAdder The fluent adder for this attachment.
     */
    public function addMediaFromStream(mixed $stream, ?string $filename = null): FileAdder
    {
        return $this->mediaSourceFactory()->fromStream($stream, $filename);
    }

    /**
     * Attach the uploaded file stored under the given request key.
     *
     * @param string $key Request file key.
     *
     * @throws InvalidArgumentException When no file exists for the key.
     *
     * @return FileAdder The fluent adder for this attachment.
     */
    public function addMediaFromRequest(string $key): FileAdder
    {
        $file = request()->file($key);

        throw_unless($file instanceof UploadedFile, InvalidArgumentException::class, "File not found for key {$key}.");

        return $this->addMedia($file);
    }

    /**
     * @param array<int, string> $keys
     *
     * @return array<int, FileAdder>
     */
    public function addMultipleMediaFromRequest(array $keys): array
    {
        $result = [];

        foreach ($keys as $key) {
            $files = request()->file($key);

            if ($files instanceof UploadedFile) {
                $result[] = $this->addMedia($files);
            } elseif (is_array($files)) {
                foreach ($files as $file) {
                    /** @var mixed $file */
                    if ($file instanceof UploadedFile) {
                        $result[] = $this->addMedia($file);
                    }
                }
            }
        }

        return $result;
    }

    /**
     * Download a remote file through the configured media downloader.
     *
     * @param string                $url      Remote file URL.
     * @param string|null           $filename Stored file name or null to keep the remote name.
     * @param array<string, string> $headers  Extra request headers.
     *
     * @throws InvalidArgumentException When the download fails.
     *
     * @return FileAdder The fluent adder for this attachment.
     */
    public function addMediaFromUrl(string $url, ?string $filename = null, array $headers = []): FileAdder
    {
        $downloaded = resolve(MediaManager::class)->downloader()->download($url, $headers);
        $file = new UploadedFile($downloaded['path'], $filename ?? $downloaded['filename'], $downloaded['mime_type'], null, true);

        return $this->addMedia($file)->markOwnedTempPath($downloaded['path']);
    }

    /**
     * Attach raw string content as a file.
     *
     * The default file name is text.txt.
     *
     * @param string      $content  Raw file content.
     * @param string|null $filename Stored file name or null for the default.
     *
     * @return FileAdder The fluent adder for this attachment.
     */
    public function addMediaFromString(string $content, ?string $filename = null): FileAdder
    {
        return $this->mediaSourceFactory()->fromString($content, $filename);
    }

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
     * Delete this model while keeping its media records and files.
     *
     * @return bool True when the model was deleted.
     */
    public function deletePreservingMedia(): bool
    {
        $this->mediaPreservedOnDelete = true;

        return (bool) $this->delete();
    }

    /**
     * Handle media cleanup after the owning model was deleted.
     *
     * Soft-deleted models keep their media; hard-deleted models lose it
     * unless deletePreservingMedia() marked this instance.
     *
     * @internal Called by the trait's deleted hook; not part of the public media API.
     */
    public function handleMediaAfterModelDeleted(): void
    {
        if ($this->mediaPreservedOnDelete) {
            return;
        }

        if ($this->usesSoftDeletes()) {
            return;
        }

        $this->deleteAllMediaCollections();
    }

    /**
     * @internal Called by the trait's forceDeleted listener; not part of the public media API.
     */
    public function handleMediaAfterModelForceDeleted(): void
    {
        if ($this->mediaPreservedOnDelete) {
            return;
        }

        $this->deleteAllMediaCollections();
    }

    /**
     * Queue an attachment made while the model is not saved yet.
     *
     * @internal Called by FileAdder; not part of the public media API.
     */
    public function queuePendingMedia(FileAdder $adder, string $collection, ?string $disk): void
    {
        $this->pendingMedia[] = [
            'adder'      => $adder,
            'collection' => $collection,
            'disk'       => $disk,
        ];
    }

    /**
     * Complete queued attachments of an unsaved model once it is saved.
     *
     * @internal Called by the trait's saved hook; not part of the public media API.
     */
    public function flushPendingMedia(): void
    {
        if ($this->pendingMedia === []) {
            return;
        }

        $pending = $this->pendingMedia;
        $this->pendingMedia = [];
        $failures = [];

        foreach ($pending as $item) {
            try {
                $item['adder']->completePendingToMediaCollection($item['collection'], $item['disk']);
            } catch (Throwable $throwable) {
                // One rejected attachment must not drop the rest of the queue:
                // every item is attempted and the first failure is rethrown.
                $failures[] = $throwable;
            }
        }

        if ($failures !== []) {
            throw $failures[0];
        }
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
     * @param array<int, string>|null $keys Null attaches every uploaded file key.
     *
     * @return array<int, FileAdder>
     */
    public function addAllMediaFromRequest(?array $keys = null): array
    {
        if ($keys !== null) {
            return $this->addMultipleMediaFromRequest($keys);
        }

        /** @var mixed $files */
        $files = request()->file();

        if (! is_array($files)) {
            return [];
        }

        $resolved = [];

        foreach ($files as $key => $value) {
            if (! is_string($key)) {
                continue;
            }

            if ($value instanceof UploadedFile || (is_array($value) && $value !== [])) {
                $resolved[] = $key;
            }
        }

        return $this->addMultipleMediaFromRequest($resolved);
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
     * Delete every media item in a collection except the given ids.
     *
     * @param string             $collection Collection name.
     * @param array<int, string> $exceptIds  Media ids to keep.
     *
     * @return int Number of deleted media items.
     */
    public function clearMediaCollectionExcept(string $collection, array $exceptIds): int
    {
        $query = $this->media()->where('collection_name', $collection);

        if ($exceptIds !== []) {
            $query->whereNotIn('id', $exceptIds);
        }

        $media = $query->get();
        $count = 0;

        foreach ($media as $item) {
            resolve(DeleteMediaAction::class)->handle($item);
            $count++;
        }

        event(new CollectionHasBeenCleared($this, $collection));

        return $count;
    }

    /**
     * Clear all media from the given collection.
     *
     * @param string $collection Collection name.
     *
     * @return int Number of deleted media items.
     */
    public function clearMediaCollection(string $collection = 'default'): int
    {
        $media = $this->getMedia($collection);

        $count = 0;

        foreach ($media as $item) {
            resolve(DeleteMediaAction::class)->handle($item);
            $count++;
        }

        event(new CollectionHasBeenCleared($this, $collection));

        return $count;
    }

    /**
     * Reorder media within a collection.
     *
     * @param string             $collection Collection name.
     * @param array<int, string> $orderedIds Media ids in the new order.
     *
     * @throws LogicException When the trait is used outside a model.
     */
    public function reorderMedia(string $collection, array $orderedIds): void
    {
        throw_unless($this instanceof Model, LogicException::class, 'InteractsWithMedia can only be used on Eloquent models.');

        resolve(ReorderMediaAction::class)->handle($this, $collection, $orderedIds);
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
     * Register the media collections for the model.
     * Override in the model to define collections.
     */
    public function registerMediaCollections(): void
    {
        //
    }

    /**
     * Register the media conversions for the model.
     */
    public function registerMediaConversions(?Media $media = null): void
    {
        //
    }

    /**
     * Whether conversion definitions use the persisted owner instance.
     *
     * Owners opt in by declaring
     * `public bool $registerMediaConversionsUsingModelInstance = true;`.
     * The flag is read through get_object_vars() because the trait must not
     * declare the property itself: a model redeclaring it with another
     * default would be a fatal property conflict.
     */
    public function usesModelInstanceForMediaConversions(): bool
    {
        return (get_object_vars($this)['registerMediaConversionsUsingModelInstance'] ?? false) === true;
    }

    /**
     * Register a media collection and return its definition.
     *
     * @param string $name Collection name.
     *
     * @return MediaCollection The collection definition.
     */
    public function addMediaCollection(string $name): MediaCollection
    {
        $collection = new MediaCollection($name);
        $this->mediaCollections[$name] = $collection;

        return $collection;
    }

    /**
     * Register a named conversion and return its definition.
     *
     * @param string $name Conversion name.
     *
     * @return Conversion The conversion definition.
     */
    public function addMediaConversion(string $name): Conversion
    {
        $conversion = new Conversion($name);
        $this->mediaConversions[$name] = $conversion;

        return $conversion;
    }

    /**
     * Get a registered collection definition by name.
     *
     * @param string $name Collection name.
     *
     * @return MediaCollection|null The definition or null when not registered.
     */
    public function getMediaCollection(string $name): ?MediaCollection
    {
        return $this->buildMediaCollections()[$name] ?? null;
    }

    /**
     * @return array<string, MediaCollection>
     */
    public function getRegisteredMediaCollections(): array
    {
        return $this->buildMediaCollections();
    }

    /**
     * @param Media|null $media Media item the definitions are built for.
     *
     * @return array<string, Conversion> Conversion definitions by name.
     */
    public function getMediaConversions(?Media $media = null): array
    {
        return $this->buildMediaConversions($media);
    }

    /**
     * Register the saved and deleted hooks for pending media.
     *
     * Registration waits until every trait has booted. The soft deletes
     * observable may not exist before that point.
     */
    protected static function bootInteractsWithMedia(): void
    {
        // Registration is deferred until every trait has booted: the
        // forceDeleted observable only exists once SoftDeletes has booted,
        // and registering it earlier trips Eloquent's boot re-entrancy guard.
        static::whenBooted(static function (): void {
            static::saved(static function (Model $model): void {
                if ($model instanceof HasMediaContract && method_exists($model, 'flushPendingMedia')) {
                    $model->flushPendingMedia();
                }
            });

            static::deleted(static function (Model $model): void {
                if ($model instanceof HasMediaContract && method_exists($model, 'handleMediaAfterModelDeleted')) {
                    $model->handleMediaAfterModelDeleted();
                }
            });

            // forceDeleted is only an observable event on SoftDeletes models;
            // listening on the dispatcher directly works for every model and
            // simply never fires where the event is never dispatched.
            $dispatcher = static::getEventDispatcher();

            if ($dispatcher !== null) {
                $dispatcher->listen('eloquent.forceDeleted: '.static::class, static function (Model $model): void {
                    if ($model instanceof HasMediaContract && method_exists($model, 'handleMediaAfterModelForceDeleted')) {
                        $model->handleMediaAfterModelForceDeleted();
                    }
                });
            }
        });
    }

    /**
     * The using instance as a model.
     *
     *
     * @throws LogicException When the trait is used outside a model.
     *
     * @return Model This instance.
     */
    private function getModelForMedia(): Model
    {
        throw_unless($this instanceof Model, LogicException::class, 'InteractsWithMedia can only be used on Eloquent models.');

        return $this;
    }

    /**
     * Factory that builds adders from every supported source kind.
     *
     * @return MediaSourceFactory The source factory bound to this model.
     */
    private function mediaSourceFactory(): MediaSourceFactory
    {
        return new MediaSourceFactory(fn (UploadedFile $file): FileAdder => $this->addMedia($file));
    }

    /**
     * Wrap a local filesystem path as an uploaded file for the adder.
     *
     * @param string $path Local filesystem path.
     *
     * @return UploadedFile The wrapped path as an uploaded file.
     */
    private function uploadedFileFromPath(string $path): UploadedFile
    {
        return new UploadedFile($path, basename($path), MediaSourceFactory::mimeTypeOfPath($path), null, true);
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
     * Array filters that can safely narrow the query.
     *
     * Only simple identifier keys and string values are pushed down. A
     * dotted key may name a literal key or a nested path, non-string values
     * compare differently per database, and other key characters need
     * quoting, so those stay in the PHP filter.
     *
     * @param array<string, mixed>|callable(Media): bool $filters
     *
     * @return array<string, string>
     */
    private function jsonPrefilters(array|callable $filters): array
    {
        if (! is_array($filters)) {
            return [];
        }

        $prefilters = [];

        foreach ($filters as $property => $value) {
            if (is_string($property) && preg_match('/^[A-Za-z0-9_]+$/', $property) === 1 && is_string($value)) {
                $prefilters[$property] = $value;
            }
        }

        return $prefilters;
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
     * Whether the using model soft deletes its records.
     *
     * @return bool True when the SoftDeletes trait is present.
     */
    private function usesSoftDeletes(): bool
    {
        return in_array(SoftDeletes::class, class_uses_recursive($this), true);
    }

    /**
     * Delete media from every collection of this model.
     */
    private function deleteAllMediaCollections(): void
    {
        $collections = $this->media()->distinct()->pluck('collection_name');

        foreach ($collections as $collection) {
            if (is_string($collection) || is_numeric($collection)) {
                $this->clearMediaCollection((string) $collection);
            }
        }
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

    /**
     * Build collection definitions from scratch on every call.
     *
     * Stateless building avoids the previous per-instance cache, which froze
     * per-media conditional definitions after the first call on an instance.
     * Registration writes through addMediaCollection(), so the registry being
     * built is swapped in for the duration of the registration callbacks.
     *
     * @return array<string, MediaCollection>
     */
    private function buildMediaCollections(): array
    {
        $previous = $this->mediaCollections;
        $this->mediaCollections = [];

        try {
            $this->registerMediaCollections();

            return $this->mediaCollections;
        } finally {
            $this->mediaCollections = $previous;
        }
    }

    /**
     * Build conversion definitions for one media item.
     *
     * @param Media|null $media Media item the definitions are built for.
     *
     * @return array<string, Conversion> Conversion definitions by name.
     */
    private function buildMediaConversions(?Media $media): array
    {
        $previous = $this->mediaConversions;
        $this->mediaConversions = [];

        try {
            $this->registerMediaConversions($media);

            if ($media instanceof Media) {
                $collection = $this->getMediaCollection($media->collection_name);
                $callback = $collection?->mediaConversionsCallback;

                if ($callback instanceof Closure) {
                    $callback($media);
                }
            }

            return $this->mediaConversions;
        } finally {
            $this->mediaConversions = $previous;
        }
    }
}
