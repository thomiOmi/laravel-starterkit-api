<?php

declare(strict_types=1);

namespace Modules\Media\Support\Downloaders;

/**
 * Resolves every address a host name can reach.
 *
 * The downloader's SSRF guard needs all A and AAAA answers, not just the
 * first one. The contract keeps that lookup swappable so the guard can be
 * tested without network DNS.
 */
interface HostResolver
{
    /**
     * Resolve a host name to its IPv4 and IPv6 addresses.
     *
     * Returns an empty list when the host does not resolve.
     *
     * @return list<string>
     */
    public function resolve(string $host): array;
}
