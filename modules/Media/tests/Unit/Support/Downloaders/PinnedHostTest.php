<?php

declare(strict_types=1);

use Modules\Media\Support\Downloaders\PinnedHost;

covers(PinnedHost::class);

describe('PinnedHost', function (): void {
    it('builds curl resolve entries for ipv4 and ipv6 addresses', function (): void {
        $pinned = new PinnedHost('example.com', 443, ['93.184.216.34', '2606:2800:220:1:248:1893:25c8:1946']);

        expect($pinned->curlResolveEntries())->toBe([
            'example.com:443:93.184.216.34',
            'example.com:443:[2606:2800:220:1:248:1893:25c8:1946]',
        ]);
    });

    it('keeps an explicit port in every entry', function (): void {
        $pinned = new PinnedHost('example.com', 8443, ['93.184.216.34']);

        expect($pinned->curlResolveEntries())->toBe(['example.com:8443:93.184.216.34']);
    });
});
