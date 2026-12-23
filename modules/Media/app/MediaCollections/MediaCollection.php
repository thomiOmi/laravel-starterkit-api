<?php

declare(strict_types=1);

namespace Modules\Media\MediaCollections;

use Closure;
use InvalidArgumentException;
use Modules\Media\Contracts\MediaCollectionDefinition;
use Modules\Media\Enums\MediaVisibility;

/**
 * Builder for a single media collection definition.
 *
 * Configures single-file mode, size limits, accepted MIME types and
 * extensions, a custom acceptance callback, disk overrides, fallbacks per
 * conversion, visibility, collection-level conversions, and responsive opt-in.
 */
final class MediaCollection implements MediaCollectionDefinition
{
    public bool $singleFile {
        get => $this->singleFileValue;
        set {
            $this->singleFileValue = $value;
        }
    }

    public ?int $collectionSizeLimit {
        get => $this->collectionSizeLimitValue;
        set {
            $this->collectionSizeLimitValue = $value;
        }
    }

    /** @var array<int, string> */
    public array $acceptsMimeTypes {
        get => $this->acceptsMimeTypesValue;
        set {
            $this->acceptsMimeTypesValue = $value;
        }
    }

    /** @var array<int, string> */
    public array $acceptsExtensions {
        get => $this->acceptsExtensionsValue;
        set {
            $this->acceptsExtensionsValue = $value;
        }
    }

    /** @var callable|null */
    public $acceptsFile;

    public ?string $fallbackUrl {
        get => $this->fallbackUrlValue;
        set {
            $this->fallbackUrlValue = $value;
        }
    }

    public ?string $fallbackPath {
        get => $this->fallbackPathValue;
        set {
            $this->fallbackPathValue = $value;
        }
    }

    /** @var array<string, string> Fallback URLs keyed by conversion name (empty key is the original). */
    public array $fallbackUrls {
        get => $this->fallbackUrlsValue;
        set {
            $this->fallbackUrlsValue = $value;
        }
    }

    /** @var array<string, string> Fallback paths keyed by conversion name (empty key is the original). */
    public array $fallbackPaths {
        get => $this->fallbackPathsValue;
        set {
            $this->fallbackPathsValue = $value;
        }
    }

    public ?string $visibility {
        get => $this->visibilityValue;
        set {
            $this->visibilityValue = $value;
        }
    }

    public ?string $disk {
        get => $this->diskValue;
        set {
            $this->diskValue = $value;
        }
    }

    public ?string $conversionsDisk {
        get => $this->conversionsDiskValue;
        set {
            $this->conversionsDiskValue = $value;
        }
    }

    /** @var Closure|null */
    public $mediaConversionsCallback;

    public bool $generateResponsiveImages {
        get => $this->generateResponsiveImagesValue;
        set {
            $this->generateResponsiveImagesValue = $value;
        }
    }

    public string $name {
        get => $this->nameValue;
        set {
            $this->nameValue = $value;
        }
    }

    private bool $singleFileValue = false;

    private ?int $collectionSizeLimitValue = null;

    /** @var array<int, string> */
    private array $acceptsMimeTypesValue = [];

    /** @var array<int, string> */
    private array $acceptsExtensionsValue = [];

    private ?string $fallbackUrlValue = null;

    private ?string $fallbackPathValue = null;

    /** @var array<string, string> Fallback URLs keyed by conversion name (empty key is the original). */
    private array $fallbackUrlsValue = [];

    /** @var array<string, string> Fallback paths keyed by conversion name (empty key is the original). */
    private array $fallbackPathsValue = [];

    private ?string $visibilityValue = null;

    private ?string $diskValue = null;

    private ?string $conversionsDiskValue = null;

    private bool $generateResponsiveImagesValue = false;

    public function __construct(private string $nameValue) {}

    /**
     * Keep only one file: a new upload replaces the previous one.
     */
    public function singleFile(): self
    {
        $this->singleFile = true;

        return $this;
    }

    /**
     * Keep at most the given number of files, deleting the oldest on overflow.
     */
    public function onlyKeepLatest(int $limit): self
    {
        throw_if($limit < 1, InvalidArgumentException::class, 'Collection size limit must be at least 1.');

        $this->collectionSizeLimit = $limit;

        return $this;
    }

    /**
     * Set the access visibility (public or private) for this collection.
     */
    public function visibility(string $visibility): self
    {
        $normalized = strtolower(trim($visibility));

        throw_unless(
            MediaVisibility::tryFrom($normalized) instanceof MediaVisibility,
            InvalidArgumentException::class,
            'Visibility must be one of: '.implode(', ', array_column(MediaVisibility::cases(), 'value')).'.',
        );

        $this->visibility = $normalized;

        return $this;
    }

    /**
     * @param array<int, string> $mimeTypes
     */
    public function acceptsMimeTypes(array $mimeTypes): self
    {
        $this->acceptsMimeTypes = $mimeTypes;

        return $this;
    }

    /**
     * @param array<int, mixed> $extensions
     */
    public function acceptsExtensions(array $extensions): self
    {
        $normalized = [];

        foreach ($extensions as $extension) {
            if (is_string($extension) && $extension !== '') {
                $normalized[] = ltrim(strtolower($extension), '.');
            }
        }

        $this->acceptsExtensions = array_values(array_unique($normalized));

        return $this;
    }

    /**
     * Restrict accepted files with a callback receiving a File value object and the owner.
     */
    public function acceptsFile(callable $callback): self
    {
        $this->acceptsFile = $callback;

        return $this;
    }

    /**
     * Opt the collection into responsive image generation.
     */
    public function withResponsiveImages(bool $generate = true): self
    {
        $this->generateResponsiveImages = $generate;

        return $this;
    }

    /**
     * Opt the collection into responsive image generation only when the condition holds.
     *
     * A callable is evaluated immediately, so the condition can read the
     * owning model state at registration time.
     */
    public function withResponsiveImagesIf(callable|bool $condition): self
    {
        return $this->withResponsiveImages((bool) (is_callable($condition) ? $condition() : $condition));
    }

    /**
     * Store originals of this collection on the given disk.
     */
    public function useDisk(string $disk): self
    {
        $this->disk = $disk;

        return $this;
    }

    /**
     * Store derivatives of this collection on the given disk.
     */
    public function storeConversionsOnDisk(string $disk): self
    {
        $this->conversionsDisk = $disk;

        return $this;
    }

    /**
     * Register conversions scoped to this collection.
     */
    public function registerMediaConversions(Closure $callback): self
    {
        $this->mediaConversionsCallback = $callback;

        return $this;
    }

    public function useFallbackUrl(string $url, ?string $conversion = null): self
    {
        // Hooked properties reject indirect modification, so the map is read,
        // changed, and written back as a whole.
        $fallbackUrls = $this->fallbackUrls;

        if ($conversion === null) {
            $this->fallbackUrl = $url;
            $fallbackUrls[''] = $url;
        } else {
            $fallbackUrls[$conversion] = $url;
        }

        $this->fallbackUrls = $fallbackUrls;

        return $this;
    }

    public function useFallbackPath(string $path, ?string $conversion = null): self
    {
        $fallbackPaths = $this->fallbackPaths;

        if ($conversion === null) {
            $this->fallbackPath = $path;
            $fallbackPaths[''] = $path;
        } else {
            $fallbackPaths[$conversion] = $path;
        }

        $this->fallbackPaths = $fallbackPaths;

        return $this;
    }
}
