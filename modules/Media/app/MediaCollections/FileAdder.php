<?php

declare(strict_types=1);

namespace Modules\Media\MediaCollections;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Modules\Media\Actions\GenerateResponsiveImagesAction;
use Modules\Media\Actions\UploadMediaAction;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Models\Media;
use Modules\Media\Payloads\V1\MediaUploadPayload;
use Throwable;

/**
 * Fluent builder for attaching a file to a model.
 *
 * Carries source normalization, naming, custom properties, manipulations,
 * disk overrides, queue overrides, and the final dispatch to a collection.
 *
 * Usage:
 * $post->addMedia($file)->usingName('cover')->withCustomProperties(['alt' => '...'])->toMediaCollection('images');
 */
final class FileAdder
{
    private ?string $name = null;

    /** @var array<string, mixed> */
    private array $customProperties = [];

    private ?string $disk = null;

    private ?string $fileName = null;

    private bool $preservingOriginal = false;

    private ?string $conversionsDisk = null;

    private bool $generateResponsiveImages = false;

    private ?int $order = null;

    private ?string $onQueue = null;

    /** @var array<string, string> */
    private array $customHeaders = [];

    /** @var array<string, mixed> */
    private array $manipulations = [];

    /** @var callable|null */
    private $sanitizer;

    /** @var array<string, mixed> */
    private array $attributes = [];

    private ?string $sourcePathToDelete = null;

    private ?string $ownedTempPath = null;

    /** @var array{disk: string, key: string}|null */
    private ?array $diskSource = null;

    private bool $flushingPending = false;

    public function __construct(
        private readonly Model $model,
        private readonly UploadedFile $file,
    ) {}

    /**
     * Mark a local source path for deletion after a successful store.
     *
     * @internal Used by the trait when the source was a filesystem path.
     */
    public function markSourcePathForDeletion(string $path): self
    {
        $this->sourcePathToDelete = $path;

        return $this;
    }

    /**
     * Mark a temporary file owned by this adder for deletion after the store attempt.
     *
     * @internal Used for URL/base64/stream/disk sources materialised to a temp file.
     */
    public function markOwnedTempPath(string $path): self
    {
        $this->ownedTempPath = $path;

        return $this;
    }

    /**
     * Remember the disk source a copy was materialised from.
     *
     * @internal The source file is deleted after a successful store unless preservingOriginal() was called.
     */
    public function markDiskSource(string $disk, string $key): self
    {
        $this->diskSource = ['disk' => $disk, 'key' => $key];

        return $this;
    }

    /** Set the media name (defaults to the stored file name). */
    public function usingName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    /** Alias of usingName(). */
    public function setName(string $name): self
    {
        return $this->usingName($name);
    }

    /** Set the stored file name. */
    public function usingFileName(string $fileName): self
    {
        $this->fileName = $fileName;

        return $this;
    }

    /** Alias of usingFileName(). */
    public function setFileName(string $fileName): self
    {
        return $this->usingFileName($fileName);
    }

    /**
     * Set raw attributes on the media model created by this adder.
     *
     * @param  array<string, mixed>  $properties
     */
    public function withProperties(array $properties): self
    {
        $this->attributes = array_merge($this->attributes, $properties);

        return $this;
    }

    /**
     * Alias of withProperties().
     *
     * @param  array<string, mixed>  $properties
     */
    public function withAttributes(array $properties): self
    {
        return $this->withProperties($properties);
    }

    /**
     * @param  array<string, mixed>  $properties
     */
    public function withCustomProperties(array $properties): self
    {
        $this->customProperties = $properties;

        return $this;
    }

    /**
     * @param  array<string, mixed>  $manipulations
     */
    public function withManipulations(array $manipulations): self
    {
        $this->manipulations = $manipulations;

        return $this;
    }

    /** Keep the source file after storing instead of moving it. */
    public function preservingOriginal(bool $preserveOriginal = true): self
    {
        $this->preservingOriginal = $preserveOriginal;

        return $this;
    }

    /** Replace the default file name sanitizer with the given callable. */
    public function sanitizingFileName(callable $callback): self
    {
        $this->sanitizer = $callback;

        return $this;
    }

    /** Store this upload on the given disk, overriding the collection disk. */
    public function withDisk(string $disk): self
    {
        $this->disk = $disk;

        return $this;
    }

    /** Store this upload derivatives on the given disk. */
    public function storingConversionsOnDisk(string $disk): self
    {
        $this->conversionsDisk = $disk;

        return $this;
    }

    /** Generate responsive siblings for this upload. */
    public function withResponsiveImages(bool $generate = true): self
    {
        $this->generateResponsiveImages = $generate;

        return $this;
    }

    /** Set an explicit order_column for this upload. */
    public function setOrder(?int $order): self
    {
        $this->order = $order;

        return $this;
    }

    /** Force queued processing for this upload and select the queue. */
    public function onQueue(?string $queue = null): self
    {
        $this->onQueue = $queue ?? 'default';

        return $this;
    }

    /** Generate responsive siblings only when the condition is true. */
    public function withResponsiveImagesIf(bool|callable $condition): self
    {
        $generate = is_callable($condition) ? $condition() : $condition;

        return $this->withResponsiveImages((bool) $generate);
    }

    /**
     * @param  array<mixed>  $headers
     */
    public function addCustomHeaders(array $headers): self
    {
        $filtered = [];

        foreach ($headers as $key => $value) {
            if (is_string($key) && $key !== '' && is_string($value)) {
                $filtered[$key] = $value;
            }
        }

        $this->customHeaders = $filtered;

        return $this;
    }

    /**
     * Store the file on the model in the given collection.
     *
     * When the model has not been saved yet, the attachment is queued on the
     * model, completed automatically when it is saved, and an unsaved Media
     * placeholder (exists = false, no id or path yet) is returned.
     */
    public function toMediaCollection(string $collection = 'default', ?string $disk = null): Media
    {
        if (! $this->flushingPending && ! $this->model->exists && $this->model instanceof HasMedia) {
            $this->model->queuePendingMedia($this, $collection, $disk);

            $placeholder = new Media(['collection_name' => $collection]);
            $placeholder->setRelation('model', $this->model);

            return $placeholder;
        }

        try {
            $media = $this->executeToMediaCollection($collection, $disk);
        } catch (Throwable $throwable) {
            $this->cleanupOwnedTempFile();

            throw $throwable;
        }

        $this->cleanupAfterStore();

        return $media;
    }

    /**
     * Complete a queued attachment once the owning model has been saved.
     *
     * @internal Called by the owning model when its pending media flushes.
     */
    public function completePendingToMediaCollection(string $collection, ?string $disk): Media
    {
        $this->flushingPending = true;

        try {
            $media = $this->executeToMediaCollection($collection, $disk);
        } catch (Throwable $throwable) {
            $this->cleanupOwnedTempFile();

            throw $throwable;
        }

        $this->cleanupAfterStore();

        return $media;
    }

    private function cleanupAfterStore(): void
    {
        $this->cleanupOwnedTempFile();

        if ($this->preservingOriginal) {
            return;
        }

        if ($this->sourcePathToDelete !== null) {
            $this->deleteLocalFile($this->sourcePathToDelete);
        }

        if ($this->diskSource !== null) {
            Storage::disk($this->diskSource['disk'])->delete($this->diskSource['key']);
        }
    }

    private function cleanupOwnedTempFile(): void
    {
        if ($this->ownedTempPath !== null) {
            $this->deleteLocalFile($this->ownedTempPath);
        }
    }

    private function deleteLocalFile(string $path): void
    {
        if (is_file($path)) {
            File::delete($path);
        }
    }

    private function executeToMediaCollection(string $collection = 'default', ?string $disk = null): Media
    {
        $file = $this->file;

        // Handle usingFileName
        if ($this->fileName !== null) {
            $path = $file->getRealPath();
            $path = is_string($path) ? $path : $file->getPathname();
            $file = new UploadedFile($path, $this->fileName, $file->getMimeType(), null, true);
        }

        // Handle sanitizingFileName
        if ($this->sanitizer !== null) {
            $rawSanitized = ($this->sanitizer)($file->getClientOriginalName());

            if (is_string($rawSanitized)) {
                $sanitized = $rawSanitized;
            } elseif (is_int($rawSanitized) || is_float($rawSanitized)) {
                $sanitized = (string) $rawSanitized;
            } else {
                $sanitized = 'file';
            }

            $path = $file->getRealPath();
            $path = is_string($path) ? $path : $file->getPathname();
            $file = new UploadedFile($path, $sanitized, $file->getMimeType(), null, true);
        }

        $payload = new MediaUploadPayload(
            file: $file,
            collectionName: $collection,
            preservingOriginal: $this->preservingOriginal,
            conversionsDisk: $this->conversionsDisk,
            onQueue: $this->onQueue,
            customHeaders: $this->customHeaders,
            disk: $disk ?? $this->disk,
            manipulations: $this->manipulations,
        );

        // Resolve the action via container to keep Media module self-contained.
        $action = resolve(UploadMediaAction::class);

        // Determine uploader from auth context if available.
        $uploader = null;

        if (auth()->check()) {
            $authUser = auth()->user();
            if ($authUser instanceof Model) {
                $uploader = $authUser;
            }
        }

        $result = $action->handle($payload, $this->model, $uploader);

        /** @var Media $media */
        $media = $result['media'];

        // Apply custom properties, manipulations, raw attributes, name and order if provided.
        $hasCustom = $this->customProperties !== [] || $this->manipulations !== [] || $this->attributes !== [] || $this->name !== null || $this->order !== null;

        if ($hasCustom) {
            if ($this->customProperties !== [] || $this->manipulations !== []) {
                $merged = array_merge(
                    is_array($media->custom_properties) ? $media->custom_properties : [],
                    $this->customProperties
                );

                if ($this->manipulations !== []) {
                    $merged['manipulations'] = $this->manipulations;
                }

                $media->custom_properties = $merged;
            }

            if ($this->manipulations !== []) {
                $media->manipulations = array_merge(
                    is_array($media->manipulations) ? $media->manipulations : [],
                    $this->manipulations
                );
            }

            foreach ($this->attributes as $key => $value) {
                $media->setAttribute($key, $value);
            }

            if ($this->name !== null) {
                $media->name = $this->name;
            }

            if ($this->order !== null) {
                $media->order_column = $this->order;
            }

            $media->save();
        }

        $fresh = $media->fresh();

        if ($this->generateResponsiveImages && $fresh instanceof Media && $fresh->responsive_images === []) {
            resolve(GenerateResponsiveImagesAction::class)->handle($fresh);

            return $fresh->fresh() ?? $fresh;
        }

        return $fresh ?? $media;
    }
}
