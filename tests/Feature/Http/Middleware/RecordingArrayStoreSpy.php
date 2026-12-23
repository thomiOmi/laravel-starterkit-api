<?php

declare(strict_types=1);

namespace Tests\Feature\Http\Middleware;

use Illuminate\Cache\ArrayStore;

/**
 * Array-backed cache store that records every key written to it.
 *
 * The middleware derives a private hashed cache key, so tests learn the real
 * key from the store instead of duplicating the key derivation formula.
 */
final class RecordingArrayStoreSpy extends ArrayStore
{
    /** @var list<string> */
    public array $writtenKeys = [];

    /**
     * Store an item and remember the key it was stored under.
     *
     * @param string $key
     * @param mixed  $value
     * @param int    $seconds
     *
     * @return bool
     */
    public function put($key, $value, $seconds)
    {
        $this->writtenKeys[] = $key;

        return parent::put($key, $value, $seconds);
    }
}
