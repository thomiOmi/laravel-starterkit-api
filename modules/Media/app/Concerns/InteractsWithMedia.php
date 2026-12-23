<?php

declare(strict_types=1);

namespace Modules\Media\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Http\UploadedFile;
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
    use RegistersMediaCollections;
    use RegistersMediaConversions;
    use ResolvesMedia;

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
     * Whether conversion definitions use the persisted owner instance.
     *
     * Override in the owner to opt in, for example when the definitions read
     * model attributes. Each resolution then costs one owner query.
     */
    public function usesModelInstanceForMediaConversions(): bool
    {
        return false;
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
}
