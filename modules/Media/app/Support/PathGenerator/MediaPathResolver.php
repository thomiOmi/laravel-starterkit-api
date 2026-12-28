<?php

declare(strict_types=1);

namespace Modules\Media\Support\PathGenerator;

use DateTimeInterface;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use InvalidArgumentException;
use League\Flysystem\Local\LocalFilesystemAdapter;
use Modules\Media\Models\Media;
use Modules\Media\Support\MediaManager;
use RuntimeException;

/**
 * Resolves stored paths, URLs, and directories for one media item.
 *
 * Reads the media attributes and the configured path generator. The model
 * keeps the public methods as delegates, so callers do not change.
 */
final readonly class MediaPathResolver
{
    /**
     * @param Media $media Media item the paths are resolved for.
     */
    public function __construct(public Media $media) {}

    /**
     * Get the URL of the media or of one of its conversions.
     *
     * When a conversion name is provided, returns the conversion URL if it
     * exists, otherwise null.
     *
     * This is the canonical URL accessor; getFullUrl() guarantees an
     * absolute URL. The name follows Spatie's media library.
     *
     * @param string|null $conversion     Conversion name or null for the original.
     * @param bool        $trustGenerated Skip storage checks when the generated flag is set.
     *
     * @return string|null Public URL or null for private or missing files.
     */
    public function getUrl(?string $conversion = null, bool $trustGenerated = false): ?string
    {
        if (! $this->media->isPublic()) {
            return null;
        }

        $url = resolve(MediaManager::class)->urlGenerator()->getUrl($this->media, $conversion ?? '', $trustGenerated);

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
     *
     * @return string The signed URL.
     */
    public function signedUrl(?int $ttlMinutes = null, string $conversion = ''): string
    {
        $ttlMinutes ??= config()->integer('media.urls.temporary_lifetime', 10);

        if ($conversion !== '') {
            return (string) URL::temporarySignedRoute(
                'api.v1.media.file.conversion',
                now()->addMinutes($ttlMinutes),
                ['media' => $this->media->getKey(), 'conversion' => $conversion],
            );
        }

        return (string) URL::temporarySignedRoute(
            'api.v1.media.file',
            now()->addMinutes($ttlMinutes),
            ['media' => $this->media->getKey()],
        );
    }

    /**
     * Get a temporary URL for the media file or a named conversion.
     *
     * The configured URL generator builds the URL, which expires at the given moment.
     *
     * @param DateTimeInterface $expiration Moment the URL expires.
     * @param string            $conversion Conversion name or empty string for the original.
     *
     * @return string The temporary URL.
     */
    public function getTemporaryUrl(DateTimeInterface $expiration, string $conversion = ''): string
    {
        return resolve(MediaManager::class)->urlGenerator()->getTemporaryUrl($this->media, $expiration, $conversion);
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
            return $this->resolvePathGenerator()->getPath($this->media);
        }

        return $this->media->conversionPath($conversion);
    }

    /**
     * Disk that holds conversions, falling back to the original disk.
     *
     * An empty conversions_disk counts as unset, matching the upload
     * resolver that writes the column.
     *
     * @return string The conversions disk name.
     */
    public function getConversionsDisk(): string
    {
        return is_string($this->media->conversions_disk) && $this->media->conversions_disk !== ''
            ? $this->media->conversions_disk
            : $this->media->disk;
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
     *
     * @return string Absolute filesystem path.
     */
    public function getAbsolutePath(?string $conversion = null): string
    {
        $path = $this->getPath($conversion);

        throw_if($path === null || $path === '', RuntimeException::class, 'Media path is missing.');

        $disk = Storage::disk($conversion === null || $conversion === ''
            ? $this->media->disk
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
        return $this->resolvePathGenerator()->getPathForConversions($this->media);
    }

    /**
     * Directory for the on-demand derived conversion cache, resolved
     * through the media path generator (per-model overrides honored).
     *
     * @return string Storage-relative derived conversions directory.
     */
    public function getDerivedConversionsDirectory(): string
    {
        return $this->resolvePathGenerator()->getPathForDerivedConversions($this->media);
    }

    /**
     * Directory for responsive image siblings, resolved through the
     * media path generator (per-model overrides honored).
     *
     * @return string Storage-relative responsive images directory.
     */
    public function getResponsiveImagesDirectory(): string
    {
        return $this->resolvePathGenerator()->getPathForResponsiveImages($this->media);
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
     * Resolve the path generator, honoring per-model overrides from
     * the media.storage.custom_path_generators config (keyed by model class
     * or morph alias as stored in media.model_type).
     *
     * @throws InvalidArgumentException When a configured generator class is invalid.
     *
     * @return MediaPathGenerator The resolved path generator for this media.
     */
    private function resolvePathGenerator(): MediaPathGenerator
    {
        return resolve(MediaManager::class)->pathGenerator($this->media->model_type);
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

        $version = $this->media->updated_at->timestamp ?? time();
        $separator = str_contains($url, '?') ? '&' : '?';

        return $url.$separator.'v='.$version;
    }
}
