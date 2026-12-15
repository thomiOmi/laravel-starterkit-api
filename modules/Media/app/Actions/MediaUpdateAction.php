<?php

declare(strict_types=1);

namespace Modules\Media\Actions;

use Modules\Media\Models\Media;
use Modules\Media\Payloads\V1\MediaUpdatePayload;

/**
 * Apply a partial update to a media item.
 *
 * Only the whitelisted fields carried by the payload are touched; file
 * content, collection, disk, and visibility cannot change through here.
 */
final readonly class MediaUpdateAction
{
    public function handle(Media $media, MediaUpdatePayload $payload): Media
    {
        foreach ($payload->toArray() as $key => $value) {
            $media->setAttribute($key, $value);
        }

        $media->save();

        return $media;
    }
}
