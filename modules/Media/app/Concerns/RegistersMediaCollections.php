<?php

declare(strict_types=1);

namespace Modules\Media\Concerns;

use Modules\Media\MediaCollections\MediaCollection;

/**
 * Registers and builds the media collection definitions of a media-owning model.
 */
trait RegistersMediaCollections
{
    /**
     * Register the media collections for the model.
     * Override in the model to define collections.
     */
    public function registerMediaCollections(): void
    {
        //
    }

    /**
     * Register a media collection and return its definition.
     *
     * @param string $name Collection name.
     *
     * @return MediaCollection The collection definition.
     */
    public function addMediaCollection(string $name): MediaCollection
    {
        $collection = new MediaCollection($name);
        $this->mediaCollections[$name] = $collection;

        return $collection;
    }

    /**
     * Get a registered collection definition by name.
     *
     * @param string $name Collection name.
     *
     * @return MediaCollection|null The definition or null when not registered.
     */
    public function getMediaCollection(string $name): ?MediaCollection
    {
        return $this->buildMediaCollections()[$name] ?? null;
    }

    /**
     * @return array<string, MediaCollection>
     */
    public function getRegisteredMediaCollections(): array
    {
        return $this->buildMediaCollections();
    }

    /**
     * Build collection definitions from scratch on every call.
     *
     * Stateless building avoids the previous per-instance cache, which froze
     * per-media conditional definitions after the first call on an instance.
     * Registration writes through addMediaCollection(), so the registry being
     * built is swapped in for the duration of the registration callbacks.
     *
     * @return array<string, MediaCollection>
     */
    private function buildMediaCollections(): array
    {
        $previous = $this->mediaCollections;
        $this->mediaCollections = [];

        try {
            $this->registerMediaCollections();

            return $this->mediaCollections;
        } finally {
            $this->mediaCollections = $previous;
        }
    }
}
