<?php

declare(strict_types=1);

namespace Modules\Media\Concerns;

use Closure;
use Modules\Media\Models\Media;
use Modules\Media\Support\Conversions\Conversion;

/**
 * Registers and builds the media conversion definitions of a media-owning model.
 */
trait RegistersMediaConversions
{
    /**
     * Register the media conversions for the model.
     */
    public function registerMediaConversions(?Media $media = null): void
    {
        //
    }

    /**
     * Register a named conversion and return its definition.
     *
     * @param string $name Conversion name.
     *
     * @return Conversion The conversion definition.
     */
    public function addMediaConversion(string $name): Conversion
    {
        $conversion = new Conversion($name);
        $this->mediaConversions[$name] = $conversion;

        return $conversion;
    }

    /**
     * @param Media|null $media Media item the definitions are built for.
     *
     * @return array<string, Conversion> Conversion definitions by name.
     */
    public function getMediaConversions(?Media $media = null): array
    {
        return $this->buildMediaConversions($media);
    }

    /**
     * Build conversion definitions for one media item.
     *
     * @param Media|null $media Media item the definitions are built for.
     *
     * @return array<string, Conversion> Conversion definitions by name.
     */
    private function buildMediaConversions(?Media $media): array
    {
        $previous = $this->mediaConversions;
        $this->mediaConversions = [];

        try {
            $this->registerMediaConversions($media);

            if ($media instanceof Media) {
                $collection = $this->getMediaCollection($media->collection_name);
                $callback = $collection?->mediaConversionsCallback;

                if ($callback instanceof Closure) {
                    $callback($media);
                }
            }

            return $this->mediaConversions;
        } finally {
            $this->mediaConversions = $previous;
        }
    }
}
