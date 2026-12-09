<?php

declare(strict_types=1);

describe('trusted proxy parsing', function (): void {
    it('trusts no proxy when TRUSTED_PROXIES is unset', function (): void {
        expect(evaluateTrustedProxies(null))->toBeEmpty();
    });

    it('trims entries and discards blanks', function (): void {
        expect(evaluateTrustedProxies(' 10.0.0.1 , ,10.0.0.2, '))
            ->toBe(['10.0.0.1', '10.0.0.2']);
    });

    it('keeps the wildcard entry', function (): void {
        expect(evaluateTrustedProxies('*'))->toBe(['*']);
    });

    it('keeps IP addresses and CIDR ranges', function (): void {
        expect(evaluateTrustedProxies('10.0.0.0/8,192.168.1.10'))
            ->toBe(['10.0.0.0/8', '192.168.1.10']);
    });
});

/**
 * Evaluate config/app.php and return the trusted_proxies entries it builds.
 *
 * TRUSTED_PROXIES is swapped in the underlying dotenv stores (not through the
 * immutable repository) and restored afterwards, mirroring TrustedHostsTest.
 *
 * @param  string|null  $trustedProxies  temporary TRUSTED_PROXIES value, null to remove it
 * @return array<int, string>
 */
function evaluateTrustedProxies(?string $trustedProxies): array
{
    $original = swapTrustedProxiesEnv('TRUSTED_PROXIES', $trustedProxies);

    try {
        /** @var array<string, mixed> $evaluated */
        $evaluated = require config_path('app.php');

        /** @var array<int, string> $proxies */
        $proxies = $evaluated['trusted_proxies'];

        return $proxies;
    } finally {
        swapTrustedProxiesEnv('TRUSTED_PROXIES', $original);
    }
}

/**
 * Overwrite an environment variable across the dotenv stores and return the
 * previous value, or null when it was not set. Passing null removes it.
 */
function swapTrustedProxiesEnv(string $key, ?string $value): ?string
{
    $original = getenv($key);

    $original = $original === false ? null : $original;

    if ($value === null) {
        putenv($key);
        unset($_ENV[$key], $_SERVER[$key]);

        return $original;
    }

    putenv($key.'='.$value);
    $_ENV[$key] = $value;
    $_SERVER[$key] = $value;

    return $original;
}
