<?php

declare(strict_types=1);

namespace Modules\Media\Tests\Feature\Support;

use Modules\Media\Support\Downloaders\HostResolver;

/**
 * Deterministic host resolver for downloader tests.
 *
 * Keeps SSRF guard tests hermetic: no test depends on network DNS.
 */
final class FakeHostResolver implements HostResolver
{
    /**
     * @param  array<string, list<string>>  $addresses
     */
    public function __construct(private array $addresses = []) {}

    public function resolve(string $host): array
    {
        return $this->addresses[$host] ?? [];
    }
}
