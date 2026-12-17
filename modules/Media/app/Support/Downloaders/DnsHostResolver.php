<?php

declare(strict_types=1);

namespace Modules\Media\Support\Downloaders;

/**
 * Resolves host names through the platform resolver.
 *
 * IPv4 goes through gethostbynamel(), which also honors the hosts file, and
 * IPv6 through dns_get_record(). The SSRF guard treats an empty result as
 * blocked, so a host that cannot be resolved is never fetched.
 */
final readonly class DnsHostResolver implements HostResolver
{
    public function resolve(string $host): array
    {
        $addresses = [];

        $ipv4 = gethostbynamel($host);

        if (is_array($ipv4)) {
            $addresses = $ipv4;
        }

        $records = @dns_get_record($host, DNS_A | DNS_AAAA);

        if (is_array($records)) {
            foreach ($records as $record) {
                $address = $record['ip'] ?? $record['ipv6'] ?? null;

                if (is_string($address) && $address !== '') {
                    $addresses[] = $address;
                }
            }
        }

        return array_values(array_unique($addresses));
    }
}
