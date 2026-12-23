<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

afterEach(function (): void {
    TrustProxies::flushState();
    config()->set('app.trusted_proxies', []);
});

/**
 * Apply app.trusted_proxies through the provider path used at boot.
 *
 * @param array<int, string> $proxies
 */
function applyTrustedProxies(array $proxies): void
{
    config()->set('app.trusted_proxies', $proxies);
    TrustProxies::flushState();

    new AppServiceProvider(app())->boot();
}

/**
 * Build a request that arrives from a proxy and carries forwarded headers.
 */
function trustedProxyProbeRequest(): Request
{
    return Request::create('http://api.example.com/up', 'GET', server: [
        'REMOTE_ADDR'            => '10.0.0.5',
        'HTTP_X_FORWARDED_FOR'   => '203.0.113.7',
        'HTTP_X_FORWARDED_PROTO' => 'https',
    ]);
}

describe('trusted proxies', function (): void {
    it('ignores forwarded headers when no proxy is trusted', function (): void {
        applyTrustedProxies([]);

        $request = trustedProxyProbeRequest();

        (new TrustProxies)->handle($request, fn (Request $request): Response => new Response('ok'));

        expect($request->ip())->toBe('10.0.0.5')
            ->and($request->isSecure())->toBeFalse();
    });

    it('trusts a configured proxy address', function (): void {
        applyTrustedProxies(['10.0.0.5']);

        $request = trustedProxyProbeRequest();

        (new TrustProxies)->handle($request, fn (Request $request): Response => new Response('ok'));

        expect($request->ip())->toBe('203.0.113.7')
            ->and($request->isSecure())->toBeTrue();
    });

    it('trusts every proxy with the wildcard', function (): void {
        applyTrustedProxies(['*']);

        $request = trustedProxyProbeRequest();

        (new TrustProxies)->handle($request, fn (Request $request): Response => new Response('ok'));

        expect($request->ip())->toBe('203.0.113.7')
            ->and($request->isSecure())->toBeTrue();
    });

    it('trusts a proxy inside a CIDR range', function (): void {
        applyTrustedProxies(['10.0.0.0/8']);

        $request = trustedProxyProbeRequest();

        (new TrustProxies)->handle($request, fn (Request $request): Response => new Response('ok'));

        expect($request->ip())->toBe('203.0.113.7')
            ->and($request->isSecure())->toBeTrue();
    });
});
