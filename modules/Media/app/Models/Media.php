<?php

declare(strict_types=1);

namespace Modules\Media\Models;

use App\Concerns\HasDefaultBehavior;
use Closure;
use DateTimeInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\ObservedBy;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Number;
use InvalidArgumentException;
use Modules\Media\Builders\MediaBuilder;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Database\Factories\MediaFactory;
use Modules\Media\Enums\MediaProcessingStatus;
use Modules\Media\Enums\MediaVisibilityEnum;
use Modules\Media\MediaCollections\FileAdder;
use Modules\Media\MediaCollections\MediaCollection;
use Modules\Media\Observers\MediaObserver;
use Modules\Media\Policies\MediaPolicy;
use Modules\Media\Support\Conversions\Conversion;
use Modules\Media\Support\FileNamer\MediaFileNamer;
use Modules\Media\Support\PathGenerator\MediaPathGenerator;
use Modules\Media\Support\TemporaryFiles;
use Modules\Media\Support\UrlGenerator\MediaUrlGenerator;
use RuntimeException;

/**
 * One stored file owned by any Eloquent model.
 *
 * Owns the original file descriptor, access policy (visibility), derivative
 * bookkeeping (generated_conversions, responsive_images), processing state,
 * ordering, and the optional uploader. Conversions and responsive entries are
 * derived files stored under the directories owned by the configured
 * MediaPathGenerator.
 *
 * @property string $id The unique identifier for the media item.
 * @property string|null $model_type The owning model class.
 * @property string|null $model_id The owning model key.
 * @property string $collection_name The logical collection the media belongs to.
 * @property string $name The file name without extension.
 * @property string $file_name The file name with extension.
 * @property string $disk The storage disk the file is stored on.
 * @property string|null $conversions_disk The disk for conversions.
 * @property string $mime_type The MIME type of the stored file.
 * @property int $size The file size in bytes.
 * @property-read string $human_readable_size Human-readable file size (e.g. "1.5 MB").
 * @property MediaVisibilityEnum $visibility Who may access the media.
 * @property string|null $original_name The original client file name.
 * @property string|null $sha256 The SHA-256 checksum of the stored file.
 * @property array<string, mixed>|null $manipulations JSON manipulations per conversion.
 * @property array<string, mixed>|null $custom_properties Application-level metadata.
 * @property array<string, bool>|null $generated_conversions Generation flag per named conversion.
 * @property array<string, array<int, array{path: string, size: int|null, placeholder?: string, color?: string}>>|null $responsive_images JSON responsive data keyed by conversion ('original' for the source file), then by width.
 * @property array<string, mixed>|null $metadata Probe-derived metadata: oriented `width`/`height` at upload, plus any future non-queryable facts.
 * @property MediaProcessingStatus $processing_status Aggregate conversion processing state.
 * @property string|null $processing_error Short diagnostic of the last failure: failed conversion names (e.g. "Conversion failed: thumb") or an exception message. No stack traces; cleared whenever the media is marked pending, processing, or processed.
 * @property Carbon|null $processed_at Processing completion time.
 * @property int $order_column Ordering within the collection.
 * @property string|null $uploaded_by_type The uploader model class.
 * @property string|null $uploaded_by_id The uploader model key.
 */
// Only non-sensitive descriptors are mass-assignable. Ownership, disks,
// visibility, checksums, derivative bookkeeping, and processing state are
// written internally via forceFill/forceCreate so a stray fill() can never
// reassign or expose a media item. In local/testing the framework strict
// mode throws on the discarded attributes; in production they are silently
// ignored - either way they are never applied.
#[Fillable(['collection_name', 'name', 'file_name', 'mime_type', 'size', 'original_name', 'manipulations', 'custom_properties', 'order_column'])]
#[UseEloquentBuilder(MediaBuilder::class)]
#[UseFactory(MediaFactory::class)]
#[UsePolicy(MediaPolicy::class)]
#[ObservedBy([MediaObserver::class])]
class Media extends Model
{
    use HasDefaultBehavior;

    /** @use HasFactory<MediaFactory> */
    use HasFactory;

    /** @var array<string, list<string>> Conversion directory listings, cached per instance. */
    private array $conversionFileListings = [];

    /** @var Model|false|null Cached owner resolution; false means "resolved to none". */
    private Model|false|null $resolvedOwnerCache = null;

    protected static function booted(): void
    {
        static::creating(static function (self $model): void {
            if (empty($model->name) && ! empty($model->file_name)) {
                $model->name = pathinfo($model->file_name, PATHINFO_FILENAME);
            }

            if (empty($model->file_name) && ! empty($model->name)) {
                $ext = pathinfo($model->original_name ?? $model->file_name ?? '', PATHINFO_EXTENSION) ?: 'bin';
                $model->file_name = $model->name.'.'.$ext;
            }
        });
    }

    /**
     * Get the owning model of the media.
     *
     * @return MorphTo<Model, $this>
     */
    public function model(): MorphTo
    {
        return $this->morphTo();
    }

    /**
     * Get the uploader model of the media.
     *
     * @return MorphTo<Model, $this>
     */
    public function uploadedBy(): MorphTo
    {
        return $this->morphTo(
            name: 'uploadedBy',
            type: 'uploaded_by_type',
            id: 'uploaded_by_id',
        );
    }

    /**
     * Determine whether the media belongs to the given model.
     */
    public function belongsToModel(Model $model): bool
    {
        $modelId = $this->model_id;
        $modelType = $this->model_type;

        if (! is_string($modelId) || ! is_string($modelType)) {
            return false;
        }

        $key = $model->getKey();

        if (! is_string($key) && ! is_int($key)) {
            return false;
        }

        return $modelType === $model->getMorphClass()
            && $modelId === (string) $key;
    }

    /**
     * Determine whether the media is publicly visible.
     */
    public function isPublic(): bool
    {
        return $this->visibility === MediaVisibilityEnum::Public;
    }

    /** Mark the media as actively processing derived files. */
    public function markProcessing(): void
    {
        $this->forceFill([
            'processing_status' => MediaProcessingStatus::Processing,
            'processing_error' => null,
            'processed_at' => null,
        ])->save();
    }

    /** Mark the media as waiting for queued processing. */
    public function markPending(): void
    {
        $this->forceFill([
            'processing_status' => MediaProcessingStatus::Pending,
            'processing_error' => null,
            'processed_at' => null,
        ])->save();
    }

    /** Mark the media as successfully processed. */
    public function markProcessed(): void
    {
        $this->forceFill([
            'processing_status' => MediaProcessingStatus::Processed,
            'processing_error' => null,
            'processed_at' => now(),
        ])->save();
    }

    /** Mark the media as failed and retain the processing error. */
    public function markProcessingFailed(string $reason): void
    {
        $this->forceFill([
            'processing_status' => MediaProcessingStatus::Failed,
            'processing_error' => $reason,
            'processed_at' => null,
        ])->save();
    }

    /**
     * Determine whether the media belongs to the given key via uploader.
     */
    public function isOwnedBy(string|int|null $userId): bool
    {
        if ($userId === null) {
            return false;
        }

        $uploadedById = $this->uploaded_by_id;

        return is_string($uploadedById) && $uploadedById === (string) $userId;
    }

    /**
     * Scope a query to ordered media.
     *
     * @param  Builder<static>  $query
     * @return Builder<static>
     */
    #[Scope]
    protected function ordered($query): Builder
    {
        return $query->orderBy('order_column')->oldest();
    }

    public function hasGeneratedConversion(string $name): bool
    {
        $flags = is_array($this->generated_conversions) ? $this->generated_conversions : [];

        return (bool) ($flags[$name] ?? false);
    }

    /**
     * Mark the named conversion as not generated.
     *
     * The flag key is created when absent so later atomic JSON path updates
     * operate on a non-null column containing the key.
     */
    public function markAsConversionNotGenerated(string $name): void
    {
        $flags = is_array($this->generated_conversions) ? $this->generated_conversions : [];
        $flags[$name] = false;

        $this->forceFill(['generated_conversions' => $flags])->save();
    }

    /**
     * Locate the stored file for a successfully generated named conversion.
     *
     * Conversion files are named through the configured file namer inside
     * the conversions directory; the flag decides whether a file is expected
     * to exist at all, this method only resolves where it lives.
     */
    public function conversionPath(string $name): ?string
    {
        if (! $this->hasGeneratedConversion($name)) {
            return null;
        }

        $directory = $this->getConversionsDirectory();
        $disk = Storage::disk($this->conversions_disk ?? $this->disk);
        $stem = pathinfo(resolve(MediaFileNamer::class)->conversionFileName($this->file_name, new Conversion($name)), PATHINFO_FILENAME);

        // One directory listing per media instance: the resource resolves a
        // URL for every generated conversion, which would otherwise list the
        // same storage directory repeatedly.
        $files = $this->conversionFileListings[$directory] ??= array_values($disk->files($directory));

        foreach ($files as $path) {
            if (str_starts_with(basename($path), $stem.'.')) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Oriented pixel width recorded in metadata at upload, if known.
     */
    public function width(): ?int
    {
        $metadata = is_array($this->metadata) ? $this->metadata : [];
        $width = $metadata['width'] ?? null;

        return is_numeric($width) ? (int) $width : null;
    }

    /**
     * Oriented pixel height recorded in metadata at upload, if known.
     */
    public function height(): ?int
    {
        $metadata = is_array($this->metadata) ? $this->metadata : [];
        $height = $metadata['height'] ?? null;

        return is_numeric($height) ? (int) $height : null;
    }

    /**
     * Oriented dimensions recorded in metadata at upload, if both are known.
     *
     * @return array{width: int, height: int}|null
     */
    public function dimensions(): ?array
    {
        $width = $this->width();
        $height = $this->height();

        return $width !== null && $height !== null ? ['width' => $width, 'height' => $height] : null;
    }

    /**
     * Get the public URL for the media, or null for private media.
     * When a conversion name is provided, returns the conversion URL if it exists, otherwise null.
     */
    public function url(?string $conversion = null): ?string
    {
        if (! $this->isPublic()) {
            return null;
        }

        $url = resolve(MediaUrlGenerator::class)->getUrl($this, $conversion ?? '');

        if ($url === null) {
            return null;
        }

        return $this->versionedUrl($url);
    }

    /** Get the public URL (null for private media or missing conversions). */
    public function getUrl(?string $conversion = null): ?string
    {
        return $this->url($conversion);
    }

    /**
     * Get a temporary signed URL for streaming the media.
     *
     * A null TTL falls back to the media.urls.temporary_lifetime config.
     */
    public function signedUrl(?int $ttlMinutes = null, string $conversion = ''): string
    {
        $ttlMinutes ??= config()->integer('media.urls.temporary_lifetime', 10);

        if ($conversion !== '') {
            return (string) URL::temporarySignedRoute(
                'api.v1.media.file.conversion',
                now()->addMinutes($ttlMinutes),
                ['media' => $this->getKey(), 'conversion' => $conversion],
            );
        }

        return (string) URL::temporarySignedRoute(
            'api.v1.media.file',
            now()->addMinutes($ttlMinutes),
            ['media' => $this->getKey()],
        );
    }

    /**
     * Get a temporary URL for the media file or a named conversion.
     *
     * The configured MediaUrlGenerator builds the URL, which expires at the given moment.
     */
    public function getTemporaryUrl(DateTimeInterface $expiration, string $conversion = ''): string
    {
        return resolve(MediaUrlGenerator::class)->getTemporaryUrl($this, $expiration, $conversion);
    }

    /** Alias of url(). */
    public function getFullUrl(?string $conversion = null): ?string
    {
        return $this->url($conversion);
    }

    /** Get the stored path of the original or of a named conversion. */
    public function getPath(?string $conversion = null): ?string
    {
        if ($conversion === null || $conversion === '') {
            return $this->resolvePathGenerator()->getPath($this);
        }

        return $this->conversionPath($conversion);
    }

    /**
     * Directory for eager named conversions, resolved through the
     * media path generator (per-model overrides honored).
     */
    public function getConversionsDirectory(): string
    {
        return $this->resolvePathGenerator()->getPathForConversions($this);
    }

    /**
     * Directory for the on-demand derived conversion cache, resolved
     * through the media path generator (per-model overrides honored).
     */
    public function getDerivedConversionsDirectory(): string
    {
        return $this->resolvePathGenerator()->getPathForDerivedConversions($this);
    }

    /**
     * Directory for responsive image siblings, resolved through the
     * media path generator (per-model overrides honored).
     */
    public function getResponsiveImagesDirectory(): string
    {
        return $this->resolvePathGenerator()->getPathForResponsiveImages($this);
    }

    /**
     * Resolve the path generator, honoring per-model overrides from
     * the media.storage.custom_path_generators config (keyed by model class
     * or morph alias as stored in media.model_type).
     */
    private function resolvePathGenerator(): MediaPathGenerator
    {
        /** @var array<array-key, mixed> $overrides */
        $overrides = config()->array('media.storage.custom_path_generators', []);

        $modelType = $this->model_type;

        if (is_string($modelType) && $modelType !== '' && array_key_exists($modelType, $overrides)) {
            $class = $overrides[$modelType];

            throw_unless(is_string($class) && is_a($class, MediaPathGenerator::class, true), InvalidArgumentException::class, 'Invalid media path generator class configured for model type ['.$modelType.'].');

            $custom = resolve($class);

            throw_unless($custom instanceof MediaPathGenerator, InvalidArgumentException::class, 'Invalid media path generator class configured for model type ['.$modelType.'].');

            return $custom;
        }

        /** @var MediaPathGenerator $generator */
        $generator = resolve(MediaPathGenerator::class);

        return $generator;
    }

    /**
     * Attach a ?v=xx cache-busting query string when version_urls is enabled.
     */
    private function versionedUrl(string $url): string
    {
        if (! config()->boolean('media.urls.versioned', false)) {
            return $url;
        }

        $version = $this->updated_at->timestamp ?? time();
        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator.'v='.$version;
    }

    /** Get the URL, or the given fallback when it is unavailable. */
    public function getFullUrlOrFallback(?string $conversion = null, ?string $fallback = null): ?string
    {
        return $this->url($conversion) ?? $fallback;
    }

    /**
     * Human-readable size of the stored file (e.g. "1.5 MB").
     *
     * @return Attribute<string, never>
     */
    protected function humanReadableSize(): Attribute
    {
        return Attribute::get(fn (): string => Number::fileSize($this->size));
    }

    /**
     * Return the URL of the first available conversion in the given preference order.
     *
     * Falls back to the original file URL when none of the conversions is
     * available (or when the list is empty).
     *
     * @param  array<int, string>  $conversions
     */
    public function getAvailableUrl(array $conversions = []): ?string
    {
        foreach ($conversions as $conversion) {
            $url = $this->url($conversion);

            if ($url !== null) {
                return $url;
            }
        }

        return $this->url();
    }

    /**
     * Duplicate this media item onto another model, keeping this item intact.
     *
     * The copy is created through the target model's FileAdder, so the
     * target's collection rules and conversions apply. Name, custom
     * properties, manipulations, and uploader are transferred.
     *
     * @param  Closure(FileAdder): void|null  $fileAdderCallback
     */
    public function copy(Model $target, string $collection = 'default', ?string $disk = null, ?string $fileName = null, ?Closure $fileAdderCallback = null): Media
    {
        throw_unless($target instanceof HasMedia, RuntimeException::class, 'Target model must implement HasMedia.');

        $sourcePath = $this->getPath();
        throw_unless(is_string($sourcePath) && $sourcePath !== '', RuntimeException::class, 'Media path is missing.');

        $stream = Storage::disk($this->disk)->readStream($sourcePath);
        throw_unless(is_resource($stream), RuntimeException::class, 'Media file could not be read.');

        $tempPath = TemporaryFiles::create('media-copy');

        try {
            TemporaryFiles::writeStream($stream, $tempPath);
            fclose($stream);

            $adder = $target->addMedia(new UploadedFile($tempPath, $fileName ?? $this->file_name, $this->mime_type, null, true))
                ->usingName($this->name)
                ->withCustomProperties(is_array($this->custom_properties) ? $this->custom_properties : [])
                ->withManipulations(is_array($this->manipulations) ? $this->manipulations : []);

            if ($fileAdderCallback instanceof Closure) {
                $fileAdderCallback($adder);
            }

            $copied = $adder->toMediaCollection($collection, $disk);
            throw_unless($copied->exists, RuntimeException::class, 'Copying the media did not produce a media record.');

            if ($this->uploaded_by_type !== null && $this->uploaded_by_id !== null) {
                $copied->forceFill([
                    'uploaded_by_type' => $this->uploaded_by_type,
                    'uploaded_by_id' => $this->uploaded_by_id,
                ])->save();
            }

            return $copied->fresh() ?? $copied;
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }

            TemporaryFiles::delete($tempPath);
        }
    }

    /**
     * Move this media item to another model, deleting this item afterwards.
     *
     * @param  Closure(FileAdder): void|null  $fileAdderCallback
     */
    public function move(Model $target, string $collection = 'default', ?string $disk = null, ?string $fileName = null, ?Closure $fileAdderCallback = null): Media
    {
        $moved = $this->copy($target, $collection, $disk, $fileName, $fileAdderCallback);
        $this->delete();

        return $moved;
    }

    /**
     * Determine whether the owning collection opted into responsive images.
     */
    public function wantsResponsiveImages(): bool
    {
        if (! str_starts_with($this->mime_type, 'image/')) {
            return false;
        }

        $owner = $this->resolvedOwner();

        if (! $owner instanceof HasMedia) {
            return false;
        }

        $collection = $owner->getMediaCollection($this->collection_name);

        return $collection instanceof MediaCollection && $collection->generateResponsiveImages;
    }

    /**
     * Resolve the owning model, honouring a configured morph map.
     *
     * The result is cached per instance: resources and the conversion engine
     * ask for the owner several times while handling one media item. The
     * eager-loaded morph relation is reused when present.
     */
    public function resolvedOwner(): ?Model
    {
        if ($this->resolvedOwnerCache !== null) {
            return $this->resolvedOwnerCache instanceof Model ? $this->resolvedOwnerCache : null;
        }

        $type = $this->model_type;

        if (! is_string($type) || $type === '' || $this->model_id === null) {
            $this->resolvedOwnerCache = false;

            return null;
        }

        if ($this->relationLoaded('model')) {
            $loaded = $this->getRelation('model');
            $resolved = $loaded instanceof Model ? $loaded : null;
            $this->resolvedOwnerCache = $resolved ?? false;

            return $resolved;
        }

        $class = Relation::getMorphedModel($type) ?? $type;

        if (! class_exists($class) || ! is_a($class, Model::class, true)) {
            $this->resolvedOwnerCache = false;

            return null;
        }

        // Explicit query instead of lazy-loading the morph relation: the
        // application disables lazy loading outside local environments.
        $probe = new $class;
        $resolved = $probe->newQuery()->whereKey($this->model_id)->first();
        $this->resolvedOwnerCache = $resolved ?? false;

        return $resolved;
    }

    /**
     * Build a srcset attribute value from generated responsive images.
     *
     * Returns null for private media or when no responsive images exist for
     * the requested conversion (the original file when none is given).
     */
    public function getSrcset(?string $conversion = null): ?string
    {
        $urls = $this->getResponsiveImageUrls($conversion);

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
    public function getResponsiveImageUrls(?string $conversion = null): array
    {
        if (! $this->isPublic()) {
            return [];
        }

        $disk = Storage::disk($this->conversions_disk ?? $this->disk);
        $urls = [];

        foreach ($this->responsiveEntries($conversion) as $width => $info) {
            $urls[$width] = $disk->url($info['path']);
        }

        return $urls;
    }

    /**
     * Tiny placeholder data URI for one conversion key ('original' by default).
     */
    public function getPlaceholder(?string $conversion = null): ?string
    {
        $entries = $this->responsiveEntries($conversion);
        $first = $entries === [] ? null : reset($entries);
        $placeholder = is_array($first) ? ($first['placeholder'] ?? null) : null;

        return is_string($placeholder) ? $placeholder : null;
    }

    /**
     * Dominant placeholder color for one conversion key ('original' by default).
     */
    public function getPlaceholderColor(?string $conversion = null): ?string
    {
        $entries = $this->responsiveEntries($conversion);
        $first = $entries === [] ? null : reset($entries);
        $color = is_array($first) ? ($first['color'] ?? null) : null;

        return is_string($color) ? $color : null;
    }

    /**
     * Responsive entries for one conversion key ('original' by default).
     *
     * @return array<int, array{path: string, size: int|null, placeholder?: string, color?: string}>
     */
    private function responsiveEntries(?string $conversion = null): array
    {
        $all = is_array($this->responsive_images) ? $this->responsive_images : [];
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

    /** Read a custom property with a default. */
    public function getCustomProperty(string $name, mixed $default = null): mixed
    {
        $props = $this->custom_properties;

        if (! is_array($props)) {
            return $default;
        }

        return $props[$name] ?? $default;
    }

    /** Set a custom property (persist with save()). */
    public function setCustomProperty(string $name, mixed $value): self
    {
        $props = is_array($this->custom_properties) ? $this->custom_properties : [];
        $props[$name] = $value;
        $this->custom_properties = $props;

        return $this;
    }

    /** Remove a custom property (persist with save()). */
    public function forgetCustomProperty(string $name): self
    {
        $props = is_array($this->custom_properties) ? $this->custom_properties : [];
        unset($props[$name]);
        $this->custom_properties = $props;

        return $this;
    }

    /** Determine whether a custom property exists. */
    public function hasCustomProperty(string $name): bool
    {
        $props = $this->custom_properties;

        return is_array($props) && array_key_exists($name, $props);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size' => 'integer',
            'visibility' => MediaVisibilityEnum::class,
            'metadata' => 'array',
            'manipulations' => 'array',
            'custom_properties' => 'array',
            'generated_conversions' => 'array',
            'responsive_images' => 'array',
            'processing_status' => MediaProcessingStatus::class,
            'processed_at' => 'datetime',
            'order_column' => 'integer',
        ];
    }
}
