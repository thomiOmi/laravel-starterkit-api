<?php

declare(strict_types=1);

namespace Modules\Media\Support\Downloaders;

/**
 * Validated host addresses pinned to the outbound connection.
 *
 * The SSRF guard resolves a host once and validates every answer; curl then
 * connects to exactly those addresses instead of resolving the name again,
 * which closes the DNS-rebinding window between the check and the request.
 */
final readonly class PinnedHost
{
    /**
     * @param  list<string>  $addresses  Validated public IPv4/IPv6 addresses.
     */
    public function __construct(
        public string $host,
        public int $port,
        public array $addresses,
    ) {}

    /**
     * Entries for CURLOPT_RESOLVE in "host:port:address" form.
     *
     * IPv6 addresses are bracketed because the address part is colon
     * separated from the host and port.
     *
     * @return list<string>
     */
    public function curlResolveEntries(): array
    {
        $entries = [];

        foreach ($this->addresses as $address) {
            $entries[] = $this->host.':'.$this->port.':'.(str_contains($address, ':') ? '['.$address.']' : $address);
        }

        return $entries;
    }
}
