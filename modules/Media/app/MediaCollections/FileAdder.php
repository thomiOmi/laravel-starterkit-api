<?php

declare(strict_types=1);

namespace Modules\Media\MediaCollections;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Modules\Media\Actions\GenerateResponsiveImagesAction;
use Modules\Media\Actions\UploadMediaAction;
use Modules\Media\Models\Media;
use Modules\Media\Payloads\V1\MediaUploadPayload;

/**
 * Fluent builder for attaching media to a model (Spatie FileAdder equivalent).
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

    public function __construct(
        private readonly Model $model,
        private readonly UploadedFile $file,
    ) {}

    public function usingName(string $name): self
    {
        $this->name = $name;

        return $this;
    }

    public function usingFileName(string $fileName): self
    {
        $this->fileName = $fileName;

        return $this;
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

    public function preservingOriginal(): self
    {
        $this->preservingOriginal = true;

        return $this;
    }

    public function sanitizingFileName(callable $callback): self
    {
        $this->sanitizer = $callback;

        return $this;
    }

    public function withDisk(string $disk): self
    {
        $this->disk = $disk;

        return $this;
    }

    public function storingConversionsOnDisk(string $disk): self
    {
        $this->conversionsDisk = $disk;

        return $this;
    }

    public function withResponsiveImages(bool $generate = true): self
    {
        $this->generateResponsiveImages = $generate;

        return $this;
    }

    public function setOrder(?int $order): self
    {
        $this->order = $order;

        return $this;
    }

    public function onQueue(?string $queue = null): self
    {
        $this->onQueue = $queue ?? 'default';

        return $this;
    }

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

    public function toMediaCollection(string $collection = 'default', ?string $disk = null): Media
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

        // Apply custom properties, manipulations, name and order if provided.
        $hasCustom = $this->customProperties !== [] || $this->manipulations !== [] || $this->name !== null || $this->order !== null;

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

            if ($this->name !== null) {
                $media->original_name = $this->name;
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
