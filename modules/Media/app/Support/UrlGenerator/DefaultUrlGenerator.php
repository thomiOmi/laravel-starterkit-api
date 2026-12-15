<?php

declare(strict_types=1);

namespace Modules\Media\Support\UrlGenerator;

use DateTimeInterface;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Modules\Media\Models\Media;
use Override;
use Throwable;

/**
 * Resolves URLs for stored media through the configured disk.
 *
 * Public media gets a direct disk URL; private media has none until a caller
 * asks for a temporary signed URL.
 */
final readonly class DefaultUrlGenerator implements MediaUrlGenerator
{
    #[Override]
    public function getUrl(Media $media, string $conversion = ''): ?string
    {
        if (! $media->isPublic()) {
            return null;
        }

        if ($conversion !== '') {
            $path = $media->conversionPath($conversion);

            return is_string($path)
                ? Storage::disk($media->conversions_disk ?? $media->disk)->url($path)
                : null;
        }

        $path = $media->getPath();

        return is_string($path) ? Storage::disk($media->disk)->url($path) : null;
    }

    #[Override]
    public function getTemporaryUrl(Media $media, DateTimeInterface $expiration, string $conversion = ''): string
    {
        $diskName = $conversion === '' ? $media->disk : ($media->conversions_disk ?? $media->disk);
        $disk = Storage::disk($diskName);
        $path = $conversion === '' ? $media->getPath() : $media->conversionPath($conversion);

        if (is_string($path)) {
            try {
                return $disk->temporaryUrl($path, $expiration);
            } catch (Throwable) {
                // Fall through to the signed route for the original file.
            }
        }

        if ($conversion !== '') {
            return (string) URL::temporarySignedRoute(
                'api.v1.media.file.conversion',
                $expiration,
                ['media' => $media->getKey(), 'conversion' => $conversion],
            );
        }

        return (string) URL::temporarySignedRoute(
            'api.v1.media.file',
            $expiration,
            ['media' => $media->getKey()],
        );
    }

    #[Override]
    public function getTemporaryUrlForMinutes(Media $media, int $ttlMinutes, string $conversion = ''): string
    {
        return $this->getTemporaryUrl($media, now()->addMinutes($ttlMinutes), $conversion);
    }
}
