<?php

declare(strict_types=1);

namespace Modules\Media\Support\UrlGenerator;

use DateTimeInterface;
use Modules\Media\Models\Media;

/**
 * Strategy for building media URLs.
 *
 * Receives the media model and an optional conversion name, and returns null
 * for an original when no public URL exists. Swappable through
 * media.urls.generator.
 */
interface MediaUrlGenerator
{
    /**
     * Public URL for the media or a named conversion, null when unavailable.
     */
    public function getUrl(Media $media, string $conversion = '', bool $trustGenerated = false): ?string;

    /**
     * Temporary URL expiring at the given moment.
     */
    public function getTemporaryUrl(Media $media, DateTimeInterface $expiration, string $conversion = ''): string;
}
