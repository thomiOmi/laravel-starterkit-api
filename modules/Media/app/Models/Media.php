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
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Number;
use InvalidArgumentException;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Modules\Media\Builders\MediaBuilder;
use Modules\Media\Contracts\ConversionDefinition;
use Modules\Media\Contracts\HasMedia;
use Modules\Media\Contracts\MediaAdder;
use Modules\Media\Contracts\MediaItem;
use Modules\Media\Database\Factories\MediaFactory;
use Modules\Media\Enums\MediaVisibility;
use Modules\Media\MediaCollections\MediaCollection;
use Modules\Media\Observers\MediaObserver;
use Modules\Media\Policies\MediaPolicy;
use Modules\Media\Services\MediaTransferService;
use Modules\Media\Support\Conversions\Conversion;
use Modules\Media\Support\MediaManager;
use Modules\Media\Support\PathGenerator\MediaPathGenerator;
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
 * @property string      $id               The unique identifier for the media item.
 * @property string|null $model_type       The owning model class.
 * @property string|null $model_id         The owning model key.
 * @property string      $collection_name  The logical collection the media belongs to.
 * @property string      $name             The file name without extension.
 * @property string      $file_name        The file name with extension.
 * @property string      $disk             The storage disk the file is stored on.
 * @property string|null $conversions_disk The disk for conversions.
 * @property string      $mime_type        The MIME type of the stored file.
 * @property int         $size             The file size in bytes.
 * @property-read string $human_readable_size Human-readable file size (e.g. "1.5 MB").
 * @property MediaVisibility                                                                                           $visibility            Who may access the media.
 * @property string|null                                                                                               $original_name         The original client file name.
 * @property string|null                                                                                               $sha256                The SHA-256 checksum of the stored file.
 * @property array<string, mixed>|null                                                                                 $manipulations         JSON manipulations per conversion.
 * @property array<string, mixed>|null                                                                                 $custom_properties     Application-level metadata.
 * @property array<string, bool>|null                                                                                  $generated_conversions Generation flag per named conversion.
 * @property array<string, array<int, array{path: string, size: int|null, placeholder?: string, color?: string}>>|null $responsive_images     JSON responsive data keyed by conversion ('original' for the source file), then by width.
 * @property array<string, mixed>|null                                                                                 $metadata              Probe-derived metadata: oriented `width`/`height` at upload, plus any future non-queryable facts.
 * @property int                                                                                                       $order_column          Ordering within the collection.
 * @property string|null                                                                                               $uploaded_by_type      The uploader model class.
 * @property string|null                                                                                               $uploaded_by_id        The uploader model key.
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
class Media extends Model implements MediaItem
{
    use HasDefaultBehavior;

    /** @use HasFactory<MediaFactory> */
    use HasFactory;

    /** @var array<string, list<string>> Conversion directory listings, cached per instance. */
    private array $conversionFileListings = [];

    /** @var Model|false|null Cached owner resolution; false means "resolved to none". */
    private Model|false|null $resolvedOwnerCache = null;

    /** @var array<string, ConversionDefinition>|null Conversion definitions from the owner, cached per instance. */
    private ?array $resolvedConversionDefinitions = null;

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
     *
     * @param Model $model Candidate owning model.
     *
     * @return bool True when morph type and key both match this media.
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
     *
     * @return bool True only for public visibility.
     */
    public function isPublic(): bool
    {
        return $this->visibility === MediaVisibility::Public;
    }

    /**
     * Determine whether the media belongs to the given key via uploader.
     *
     * @param string|int|null $userId Candidate uploader key.
     *
     * @return bool True when the uploader key matches.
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
     * Whether the named conversion has been generated successfully.
     *
     * @param string $name Conversion name.
     *
     * @return bool True only when the generated flag for the name is set.
     */
    public function hasGeneratedConversion(string $name): bool
    {
        $flags = is_array($this->generated_conversions) ? $this->generated_conversions : [];

        return (bool) ($flags[$name] ?? false);
    }

    /**
     * All recorded conversion flags.
     *
     * Key presence means the conversion was attempted. The value tells
     * whether it succeeded.
     *
     * @return Collection<string, bool>
     */
    public function getGeneratedConversions(): Collection
    {
        return collect(is_array($this->generated_conversions) ? $this->generated_conversions : []);
    }

    /**
     * Mark the named conversion as not generated.
     *
     * The flag key is created when absent so later atomic JSON path updates
     * operate on a non-null column containing the key.
     *
     * @param string $name Conversion name.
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
     *
     * @param string $name Conversion name.
     *
     * @return string|null Storage-relative path or null when not generated.
     */
    public function conversionPath(string $name): ?string
    {
        $candidate = $this->conversionPathCandidate($name);

        // The recorded definition gives the exact output extension, so the
        // common case needs no directory listing (a network LIST on remote
        // disks). The listing stays as the fallback for legacy files.
        if ($candidate !== null && Storage::disk($this->getConversionsDisk())->exists($candidate)) {
            return $candidate;
        }

        if (! $this->hasGeneratedConversion($name)) {
            return null;
        }

        $directory = $this->getConversionsDirectory();
        $disk = Storage::disk($this->getConversionsDisk());
        $stem = pathinfo(resolve(MediaManager::class)->fileNamer()->conversionFileName($this->file_name, new Conversion($name)), PATHINFO_FILENAME);

        // One directory listing per media instance: the resource resolves a
        // URL for every generated conversion, which would otherwise list the
        // same storage directory repeatedly.
        $files = $this->conversionFileListings[$directory] ??= $disk->files($directory);

        foreach ($files as $path) {
            if (str_starts_with(basename($path), $stem.'.')) {
                return $path;
            }
        }

        return null;
    }

    /**
     * Deterministic storage path of a generated conversion, without storage access.
     *
     * Null when the conversion was not generated or the owning model has no
     * definition that fixes the output extension.
     *
     * @param string $name Conversion name.
     *
     * @return string|null Storage-relative path or null when it cannot be predicted.
     */
    public function conversionPathCandidate(string $name): ?string
    {
        if (! $this->hasGeneratedConversion($name)) {
            return null;
        }

        $extension = $this->conversionExtension($name);

        if ($extension === null) {
            return null;
        }

        $stem = pathinfo(resolve(MediaManager::class)->fileNamer()->conversionFileName($this->file_name, new Conversion($name)), PATHINFO_FILENAME);

        return $this->getConversionsDirectory().'/'.$stem.'.'.$extension;
    }

    /**
     * Names of the conversions defined for this media.
     *
     * Definitions come from the owning model, so an unresolvable owner has
     * no conversion names.
     *
     * @return array<int, string> Conversion names.
     */
    public function getMediaConversionNames(): array
    {
        $owner = $this->resolvedOwner();

        if (! $owner instanceof HasMedia) {
            return [];
        }

        return array_keys($owner->getMediaConversions($this));
    }

    /**
     * Whether responsive image entries were generated.
     *
     * @param string $conversionName Conversion key or empty string for the original.
     *
     * @return bool True when at least one responsive entry exists for the key.
     */
    public function hasResponsiveImages(string $conversionName = ''): bool
    {
        $key = $conversionName !== '' ? $conversionName : 'original';
        $responsive = is_array($this->responsive_images) ? $this->responsive_images : [];
        $entries = $responsive[$key] ?? null;

        return is_array($entries) && $entries !== [];
    }

    /**
     * Oriented pixel width recorded in metadata at upload, if known.
     *
     * @return int|null Pixel width or null when unknown.
     */
    public function width(): ?int
    {
        $metadata = is_array($this->metadata) ? $this->metadata : [];
        $width = $metadata['width'] ?? null;

        return is_numeric($width) ? (int) $width : null;
    }

    /**
     * Oriented pixel height recorded in metadata at upload, if known.
     *
     * @return int|null Pixel height or null when unknown.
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
     *
     * This is the canonical URL accessor; getFullUrl() guarantees an
     * absolute URL. The name follows Spatie's media library.
     *
     * @param string|null $conversion Conversion name or null for the original.
     *
     * @return string|null Public URL or null for private or missing files.
     */
    public function getUrl(?string $conversion = null): ?string
    {
        if (! $this->isPublic()) {
            return null;
        }

        $url = resolve(MediaManager::class)->urlGenerator()->getUrl($this, $conversion ?? '');

        if ($url === null) {
            return null;
        }

        return $this->versionedUrl($url);
    }

    /**
     * Get a temporary signed URL for streaming the media.
     *
     * A null TTL falls back to the media.urls.temporary_lifetime config.
     *
     * @param int|null $ttlMinutes Lifetime in minutes or null for the config default.
     * @param string   $conversion Conversion name or empty string for the original.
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
     * The configured URL generator builds the URL, which expires at the given moment.
     *
     * @param DateTimeInterface $expiration Moment the URL expires.
     * @param string            $conversion Conversion name or empty string for the original.
     */
    public function getTemporaryUrl(DateTimeInterface $expiration, string $conversion = ''): string
    {
        return resolve(MediaManager::class)->urlGenerator()->getTemporaryUrl($this, $expiration, $conversion);
    }

    /**
     * Get an absolute URL, including the application domain.
     *
     * getUrl() returns whatever the disk returns, which may already be
     * absolute; this method runs it through the URL generator so a relative
     * disk URL gains the application domain.
     *
     * @param string|null $conversion Conversion name or null for the original.
     *
     * @return string|null Absolute URL or null when there is no public URL.
     */
    public function getFullUrl(?string $conversion = null): ?string
    {
        $url = $this->getUrl($conversion);

        return $url === null ? null : url($url);
    }

    /**
     * Get the stored path of the original or of a named conversion.
     *
     * @param string|null $conversion Conversion name or null for the original.
     *
     * @return string|null Storage-relative path or null when it cannot be resolved.
     */
    public function getPath(?string $conversion = null): ?string
    {
        if ($conversion === null || $conversion === '') {
            return $this->resolvePathGenerator()->getPath($this);
        }

        return $this->conversionPath($conversion);
    }

    /**
     * Disk that holds conversions, falling back to the original disk.
     *
     * An empty conversions_disk counts as unset, matching the upload
     * resolver that writes the column.
     */
    public function getConversionsDisk(): string
    {
        return is_string($this->conversions_disk) && $this->conversions_disk !== ''
            ? $this->conversions_disk
            : $this->disk;
    }

    /**
     * Absolute filesystem path of the original or a named conversion.
     *
     * Only local disks expose a filesystem path. Spatie's getPath() returns
     * this value; getPath() here is the storage-relative path
     * (Spatie's getPathRelativeToRoot()).
     *
     * @param string|null $conversion Conversion name or null for the original.
     *
     * @throws RuntimeException When the media path or the local disk is missing.
     */
    public function getAbsolutePath(?string $conversion = null): string
    {
        $path = $this->getPath($conversion);

        throw_if($path === null || $path === '', RuntimeException::class, 'Media path is missing.');

        $disk = Storage::disk($conversion === null || $conversion === ''
            ? $this->disk
            : $this->getConversionsDisk());

        throw_unless(
            $disk->getAdapter() instanceof LocalFilesystemAdapter,
            RuntimeException::class,
            'The media disk has no local filesystem path.',
        );

        return $disk->path($path);
    }

    /**
     * Directory for eager named conversions, resolved through the
     * media path generator (per-model overrides honored).
     *
     * @return string Storage-relative conversions directory.
     */
    public function getConversionsDirectory(): string
    {
        return $this->resolvePathGenerator()->getPathForConversions($this);
    }

    /**
     * Directory for the on-demand derived conversion cache, resolved
     * through the media path generator (per-model overrides honored).
     *
     * @return string Storage-relative derived conversions directory.
     */
    public function getDerivedConversionsDirectory(): string
    {
        return $this->resolvePathGenerator()->getPathForDerivedConversions($this);
    }

    /**
     * Directory for responsive image siblings, resolved through the
     * media path generator (per-model overrides honored).
     *
     * @return string Storage-relative responsive images directory.
     */
    public function getResponsiveImagesDirectory(): string
    {
        return $this->resolvePathGenerator()->getPathForResponsiveImages($this);
    }

    /**
     * Return the URL of the first available conversion in the given preference order.
     *
     * Falls back to the original file URL when none of the conversions is
     * available (or when the list is empty).
     *
     * @param array<int, string> $conversions Conversion names in preference order.
     *
     * @return string|null First available URL or null when none exists.
     */
    public function getAvailableUrl(array $conversions = []): ?string
    {
        foreach ($conversions as $conversion) {
            $url = $this->getUrl($conversion);

            if ($url !== null) {
                return $url;
            }
        }

        return $this->getUrl();
    }

    /**
     * Duplicate this media item onto another model, keeping this item intact.
     *
     * The copy is created through the target model's FileAdder, so the
     * target's collection rules and conversions apply. Name, custom
     * properties, manipulations, and uploader are transferred.
     *
     * @param Model                          $target            Model that receives the copy.
     * @param string                         $collection        Target collection name.
     * @param string|null                    $disk              Target disk or null for the adder default.
     * @param string|null                    $fileName          Stored file name or null to keep the source name.
     * @param Closure(MediaAdder): void|null $fileAdderCallback Optional adder customization.
     *
     * @throws RuntimeException When the target has no media contract or the copy cannot be stored.
     *
     * @return Media The copied media record on the target model.
     */
    public function copy(Model $target, string $collection = 'default', ?string $disk = null, ?string $fileName = null, ?Closure $fileAdderCallback = null): Media
    {
        return resolve(MediaTransferService::class)->copy($this, $target, $collection, $disk, $fileName, $fileAdderCallback);
    }

    /**
     * Duplicate this media item onto another model, including generated conversions.
     *
     * The conversion files and responsive siblings are copied after the new
     * media is stored. Flags follow the files that were copied successfully.
     *
     * @param Model       $target     Model that receives the copy.
     * @param string      $collection Target collection name.
     * @param string|null $disk       Target disk or null for the adder default.
     * @param string|null $fileName   Stored file name or null to keep the source name.
     *
     * @throws RuntimeException When the target has no media contract or the copy cannot be stored.
     *
     * @return Media The copied media record on the target model.
     */
    public function copyWithConversions(Model $target, string $collection = 'default', ?string $disk = null, ?string $fileName = null): Media
    {
        return $this->copy($target, $collection, $disk, $fileName, function (MediaAdder $adder): void {
            $adder->copyingConversionsFrom($this);
        });
    }

    /**
     * Move this media item to another model, deleting this item afterwards.
     *
     * @param Model                          $target            Model that receives the media.
     * @param string                         $collection        Target collection name.
     * @param string|null                    $disk              Target disk or null for the adder default.
     * @param string|null                    $fileName          Stored file name or null to keep the source name.
     * @param Closure(MediaAdder): void|null $fileAdderCallback Optional adder customization.
     *
     * @throws RuntimeException When the target has no media contract or the copy cannot be stored.
     *
     * @return Media The moved media record on the target model.
     */
    public function move(Model $target, string $collection = 'default', ?string $disk = null, ?string $fileName = null, ?Closure $fileAdderCallback = null): Media
    {
        return resolve(MediaTransferService::class)->move($this, $target, $collection, $disk, $fileName, $fileAdderCallback);
    }

    /**
     * Determine whether the owning collection opted into responsive images.
     *
     * @return bool True only for image media in an opted-in collection.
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
     *
     * @return Model|null The owning model or null when it cannot be resolved.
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
     * Read a custom property with a default.
     *
     * @param string $name    Custom property name.
     * @param mixed  $default Value returned when the property is missing.
     *
     * @return mixed The property value or the default.
     */
    public function getCustomProperty(string $name, mixed $default = null): mixed
    {
        $props = $this->custom_properties;

        if (! is_array($props)) {
            return $default;
        }

        return $props[$name] ?? $default;
    }

    /**
     * Set a custom property on this instance.
     *
     * Persist the change with save().
     *
     * @param string $name  Custom property name.
     * @param mixed  $value New property value.
     *
     * @return self This media instance for chaining.
     */
    public function setCustomProperty(string $name, mixed $value): self
    {
        $props = is_array($this->custom_properties) ? $this->custom_properties : [];
        $props[$name] = $value;
        $this->custom_properties = $props;

        return $this;
    }

    /**
     * Remove a custom property from this instance.
     *
     * Persist the change with save().
     *
     * @param string $name Custom property name.
     *
     * @return self This media instance for chaining.
     */
    public function forgetCustomProperty(string $name): self
    {
        $props = is_array($this->custom_properties) ? $this->custom_properties : [];
        unset($props[$name]);
        $this->custom_properties = $props;

        return $this;
    }

    /**
     * Determine whether a custom property exists.
     *
     * @param string $name Custom property name.
     *
     * @return bool True when the property key exists.
     */
    public function hasCustomProperty(string $name): bool
    {
        $props = $this->custom_properties;

        return is_array($props) && array_key_exists($name, $props);
    }

    /**
     * Fill the missing half of the name pair on creating.
     *
     * The other half is taken from the file name or the original name.
     */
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
     * Scope a query to ordered media.
     *
     * @param Builder<static> $query
     *
     * @return Builder<static>
     */
    #[Scope]
    protected function ordered($query): Builder
    {
        return $query->orderBy('order_column')->oldest();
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
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'size'                  => 'integer',
            'visibility'            => MediaVisibility::class,
            'metadata'              => 'array',
            'manipulations'         => 'array',
            'custom_properties'     => 'array',
            'generated_conversions' => 'array',
            'responsive_images'     => 'array',
            'order_column'          => 'integer',
        ];
    }

    /**
     * Output extension the owner's definition predicts for a conversion.
     *
     * @param string $name Conversion name.
     *
     * @return string|null Extension or null when the owner has no definition.
     */
    private function conversionExtension(string $name): ?string
    {
        if ($this->resolvedConversionDefinitions === null) {
            $owner = $this->resolvedOwner();
            $this->resolvedConversionDefinitions = $owner instanceof HasMedia ? $owner->getMediaConversions($this) : [];
        }

        $definition = $this->resolvedConversionDefinitions[$name] ?? null;

        return $definition instanceof ConversionDefinition
            ? $definition->outputExtension($this->mime_type)
            : null;
    }

    /**
     * Resolve the path generator, honoring per-model overrides from
     * the media.storage.custom_path_generators config (keyed by model class
     * or morph alias as stored in media.model_type).
     *
     *
     * @throws InvalidArgumentException When a configured generator class is invalid.
     *
     * @return MediaPathGenerator The resolved path generator for this media.
     */
    private function resolvePathGenerator(): MediaPathGenerator
    {
        return resolve(MediaManager::class)->pathGenerator($this->model_type);
    }

    /**
     * Attach a ?v=xx cache-busting query string when version_urls is enabled.
     *
     * @param string $url URL without the version query string.
     *
     * @return string URL with the version query string when enabled.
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
}
