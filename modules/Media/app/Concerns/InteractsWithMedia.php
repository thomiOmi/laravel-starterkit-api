<?php

declare(strict_types=1);

namespace Modules\Media\Concerns;

use Closure;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use LogicException;
use Modules\Media\Actions\DeleteMediaAction;
use Modules\Media\Actions\ReorderMediaAction;
use Modules\Media\Contracts\HasMedia as HasMediaContract;
use Modules\Media\Events\CollectionHasBeenCleared;
use Modules\Media\MediaCollections\FileAdder;
use Modules\Media\MediaCollections\MediaCollection;
use Modules\Media\Models\Media;
use Modules\Media\Support\Conversions\Conversion;
use Modules\Media\Support\Downloaders\MediaDownloader;
use Modules\Media\Support\TemporaryFiles;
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

    protected static function bootInteractsWithMedia(): void
    {
        // Registration is deferred until every trait has booted: the
        // forceDeleted observable only exists once SoftDeletes has booted,
        // and registering it earlier trips Eloquent's boot re-entrancy guard.
        static::whenBooted(static function (): void {
            static::saved(static function (Model $model): void {
                if ($model instanceof HasMediaContract) {
                    $model->flushPendingMedia();
                }
            });

            static::deleted(static function (Model $model): void {
                if ($model instanceof HasMediaContract) {
                    $model->handleMediaAfterModelDeleted();
                }
            });

            // forceDeleted is only an observable event on SoftDeletes models;
            // listening on the dispatcher directly works for every model and
            // simply never fires where the event is never dispatched.
            $dispatcher = static::getEventDispatcher();

            if ($dispatcher !== null) {
                $dispatcher->listen('eloquent.forceDeleted: '.static::class, static function (Model $model): void {
                    if ($model instanceof HasMediaContract) {
                        $model->handleMediaAfterModelForceDeleted();
                    }
                });
            }
        });
    }

    /**
     * Get the media owned by the model.
     *
     * @return MorphMany<Media, Model>
     */
    public function media(): MorphMany
    {
        return $this->getModelForMedia()->morphMany(Media::class, 'model');
    }

    private function getModelForMedia(): Model
    {
        throw_unless($this instanceof Model, LogicException::class, 'InteractsWithMedia can only be used on Eloquent models.');

        return $this;
    }

    /**
     * Start a fluent media attachment for the model.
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

    public function copyMedia(string|UploadedFile $file): FileAdder
    {
        return $this->addMedia($file)->preservingOriginal();
    }

    public function addMediaFromDisk(string $key, ?string $disk = null): FileAdder
    {
        $diskName = $disk ?? (string) config('filesystems.default', 'local');
        $stream = Storage::disk($diskName)->readStream($key);

        throw_unless(is_resource($stream), InvalidArgumentException::class, "File not found at {$key} on disk {$diskName}.");

        $tempPath = $this->tempPathFromStream($stream);
        fclose($stream);

        return $this->addMedia(new UploadedFile($tempPath, basename($key), $this->mimeTypeOfPath($tempPath), null, true))
            ->markOwnedTempPath($tempPath)
            ->markDiskSource($diskName, $key);
    }

    /**
     * @param  string|array<int, string>  ...$allowedMimeTypes
     */
    public function addMediaFromBase64(string $data, string|array ...$allowedMimeTypes): FileAdder
    {
        $payload = $data;

        if (str_starts_with($payload, 'data:') && str_contains($payload, ',')) {
            $payload = substr($payload, strpos($payload, ',') + 1);
        }

        $decoded = base64_decode($payload, true);

        throw_unless(is_string($decoded), InvalidArgumentException::class, 'Invalid base64 data.');

        $allowed = [];

        foreach ($allowedMimeTypes as $allowedMimeType) {
            foreach (is_array($allowedMimeType) ? $allowedMimeType : [$allowedMimeType] as $mimeType) {
                if ($mimeType !== '') {
                    $allowed[] = $mimeType;
                }
            }
        }

        return $this->addMediaFromTempSource($decoded, null, array_values(array_unique($allowed)));
    }

    public function addMediaFromStream(mixed $stream, ?string $filename = null): FileAdder
    {
        throw_unless(is_resource($stream), InvalidArgumentException::class, 'addMediaFromStream expects an open stream resource.');

        return $this->addMediaFromTempSource('', $filename, [], $stream);
    }

    /**
     * @param  array<int, string>  $allowedMimeTypes
     * @param  resource|null  $streamSource
     */
    private function addMediaFromTempSource(string $content, ?string $filename = null, array $allowedMimeTypes = [], mixed $streamSource = null): FileAdder
    {
        $tempPath = TemporaryFiles::create('media-source');

        try {
            if (is_resource($streamSource)) {
                TemporaryFiles::writeStream($streamSource, $tempPath);
            } else {
                file_put_contents($tempPath, $content);
            }

            $detectedMime = $this->mimeTypeOfPath($tempPath);

            if ($allowedMimeTypes !== []) {
                throw_unless(in_array($detectedMime, $allowedMimeTypes, true), InvalidArgumentException::class, 'The decoded file mime type is not allowed.');
            }

            return $this->addMedia(new UploadedFile($tempPath, $filename ?? 'text.txt', $detectedMime, null, true))
                ->markOwnedTempPath($tempPath);
        } catch (Throwable $throwable) {
            if (is_file($tempPath)) {
                File::delete($tempPath);
            }

            throw $throwable;
        }
    }

    private function uploadedFileFromPath(string $path): UploadedFile
    {
        return new UploadedFile($path, basename($path), $this->mimeTypeOfPath($path), null, true);
    }

    private function mimeTypeOfPath(string $path): string
    {
        $mime = @mime_content_type($path);

        return is_string($mime) && $mime !== '' ? $mime : 'application/octet-stream';
    }

    /**
     * @param  resource  $stream
     */
    private function tempPathFromStream(mixed $stream): string
    {
        return TemporaryFiles::fromStream($stream, 'media-source');
    }

    public function addMediaFromRequest(string $key): FileAdder
    {
        $file = request()->file($key);

        throw_unless($file instanceof UploadedFile, InvalidArgumentException::class, "File not found for key {$key}.");

        return $this->addMedia($file);
    }

    /**
     * @param  array<int, string>  $keys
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
     * @param  array<string, string>  $headers
     */
    public function addMediaFromUrl(string $url, ?string $filename = null, array $headers = []): FileAdder
    {
        $downloaded = resolve(MediaDownloader::class)->download($url, $headers);
        $file = new UploadedFile($downloaded['path'], $filename ?? $downloaded['filename'], $downloaded['mime_type'], null, true);

        return $this->addMedia($file)->markOwnedTempPath($downloaded['path']);
    }

    public function addMediaFromString(string $content, ?string $filename = null): FileAdder
    {
        return $this->addMediaFromTempSource($content, $filename);
    }

    /**
     * Get all media for the given collection ordered by order_column.
     *
     * @return Collection<int, Media>
     */
    /**
     * @return MorphMany<Media, Model>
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
     * @return Collection<int, Media>
     */
    public function getMedia(string $collection = 'default'): Collection
    {
        return $this->mediaQuery($collection)->ordered()->get();
    }

    public function getFirstMedia(string $collection = 'default'): ?Media
    {
        return $this->mediaQuery($collection)->ordered()->first();
    }

    public function getLastMedia(string $collection = 'default'): ?Media
    {
        return $this->mediaQuery($collection)
            ->orderByDesc('order_column')
            ->latest()
            ->first();
    }

    public function getFirstMediaUrl(string $collection = 'default', string $conversion = ''): ?string
    {
        $media = $this->getFirstMedia($collection);

        if ($media === null) {
            return $this->getFallbackMediaUrl($collection, $conversion);
        }

        if ($conversion !== '') {
            return $media->getUrl($conversion);
        }

        return $media->getUrl();
    }

    public function getLastMediaUrl(string $collection = 'default', string $conversion = ''): ?string
    {
        $media = $this->getLastMedia($collection);

        if ($media === null) {
            return $this->getFallbackMediaUrl($collection, $conversion);
        }

        if ($conversion !== '') {
            return $media->getUrl($conversion);
        }

        return $media->getUrl();
    }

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

    public function handleMediaAfterModelForceDeleted(): void
    {
        if ($this->mediaPreservedOnDelete) {
            return;
        }

        $this->deleteAllMediaCollections();
    }

    private function usesSoftDeletes(): bool
    {
        return in_array(SoftDeletes::class, class_uses_recursive($this), true);
    }

    private function deleteAllMediaCollections(): void
    {
        $collections = $this->media()->distinct()->pluck('collection_name');

        foreach ($collections as $collection) {
            if (is_string($collection) || is_numeric($collection)) {
                $this->clearMediaCollection((string) $collection);
            }
        }
    }

    public function queuePendingMedia(FileAdder $adder, string $collection, ?string $disk): void
    {
        $this->pendingMedia[] = [
            'adder' => $adder,
            'collection' => $collection,
            'disk' => $disk,
        ];
    }

    public function flushPendingMedia(): void
    {
        if ($this->pendingMedia === []) {
            return;
        }

        $pending = $this->pendingMedia;
        $this->pendingMedia = [];

        foreach ($pending as $item) {
            $item['adder']->completePendingToMediaCollection($item['collection'], $item['disk']);
        }
    }

    public function getFirstMediaSignedUrl(string $collection = 'default', ?int $ttlMinutes = null): ?string
    {
        return $this->getFirstMedia($collection)?->signedUrl($ttlMinutes);
    }

    public function getFirstMediaPath(string $collection = 'default', string $conversion = ''): ?string
    {
        $media = $this->getFirstMedia($collection);

        if ($media === null) {
            return $this->getFallbackMediaPath($collection, $conversion);
        }

        return $conversion !== '' ? $media->getPath($conversion) : $media->getPath();
    }

    public function getLastMediaPath(string $collection = 'default', string $conversion = ''): ?string
    {
        $media = $this->getLastMedia($collection);

        if ($media === null) {
            return $this->getFallbackMediaPath($collection, $conversion);
        }

        return $conversion !== '' ? $media->getPath($conversion) : $media->getPath();
    }

    /**
     * @param  array<int, string>|null  $keys  Null attaches every uploaded file key.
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

    public function hasMedia(string $collection = 'default'): bool
    {
        return $this->mediaQuery($collection)->exists();
    }

    /**
     * @param  array<int, string>  $exceptIds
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
     * @param  array<int, string>  $orderedIds
     */
    public function reorderMedia(string $collection, array $orderedIds): void
    {
        throw_unless($this instanceof Model, LogicException::class, 'InteractsWithMedia can only be used on Eloquent models.');

        resolve(ReorderMediaAction::class)->handle($this, $collection, $orderedIds);
    }

    public function getFallbackMediaUrl(string $collection, string $conversion = ''): ?string
    {
        $media = $this->getFirstMedia($collection);

        if ($media !== null) {
            return $conversion !== '' ? $media->getUrl($conversion) : $media->getUrl();
        }

        if (! $this instanceof Model) {
            return null;
        }

        $collectionDef = $this->getMediaCollection($collection);

        if ($collectionDef === null) {
            return null;
        }

        return $collectionDef->fallbackUrls[$conversion] ?? $collectionDef->fallbackUrls[''] ?? $collectionDef->fallbackUrl;
    }

    public function getFallbackMediaPath(string $collection, string $conversion = ''): ?string
    {
        $media = $this->getFirstMedia($collection);

        if ($media !== null) {
            return $conversion !== '' ? $media->getPath($conversion) : $media->getPath();
        }

        if (! $this instanceof Model) {
            return null;
        }

        $collectionDef = $this->getMediaCollection($collection);

        if ($collectionDef === null) {
            return null;
        }

        return $collectionDef->fallbackPaths[$conversion] ?? $collectionDef->fallbackPaths[''] ?? $collectionDef->fallbackPath;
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

    /** @var array<string, MediaCollection> */
    private array $mediaCollections = [];

    /** @var array<string, Conversion> */
    private array $mediaConversions = [];

    public function addMediaCollection(string $name): MediaCollection
    {
        $collection = new MediaCollection($name);
        $this->mediaCollections[$name] = $collection;

        return $collection;
    }

    public function addMediaConversion(string $name): Conversion
    {
        $conversion = new Conversion($name);
        $this->mediaConversions[$name] = $conversion;

        return $conversion;
    }

    public function getMediaCollection(string $name): ?MediaCollection
    {
        return $this->buildMediaCollections()[$name] ?? null;
    }

    /**
     * @return array<string, MediaCollection>
     */
    public function getMediaCollections(): array
    {
        return $this->buildMediaCollections();
    }

    /**
     * @return array<string, MediaCollection>
     */
    public function getRegisteredMediaCollections(): array
    {
        return $this->getMediaCollections();
    }

    /**
     * @return array<string, Conversion>
     */
    public function getMediaConversions(?Media $media = null): array
    {
        return $this->buildMediaConversions($media);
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
     * @return array<string, Conversion>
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
