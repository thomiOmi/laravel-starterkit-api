<?php

declare(strict_types=1);

use App\Support\Production\ProductionSecurityCheck;

covers(ProductionSecurityCheck::class);

beforeEach(function (): void {
    config()->set('app.debug', false);
    config()->set('app.env', 'production');
    config()->set('app.url', 'https://example.com');
    config()->set('app.frontend_url', 'https://frontend.example.com');
    config()->set('app.trusted_hosts', ['^example\.com$']);
    config()->set('cache.default', 'redis');
    config()->set('session.driver', 'redis');
    config()->set('session.secure', true);
    config()->set('session.same_site', 'lax');
    config()->set('queue.default', 'redis');
    config()->set('mail.default', 'smtp');
    config()->set('mail.from.address', 'noreply@example.com');
    config()->set('logging.default', 'daily');
    config()->set('app.key', 'base64:'.base64_encode(random_bytes(32)));
});

describe('production config', function (): void {
    it('passes all checks with production config', function (): void {
        $result = (new ProductionSecurityCheck)();

        $failed = array_filter($result, fn (array $r): bool => $r['status'] === 'fail');

        expect($failed)->toBeEmpty()
            ->and($result)->toHaveCount(20);
    });
});

describe('trusted hosts', function (): void {
    it('passes when every entry is anchored', function (): void {
        config()->set('app.trusted_hosts', ['^example\.com$', '^www\.example\.com$']);

        $check = findCheck((new ProductionSecurityCheck)(), 'TRUSTED_HOSTS');

        expect($check['status'])->toBe('pass')
            ->and($check['detail'])->toBe('TRUSTED_HOSTS has 2 trusted host(s)');
    });

    it('fails when an entry is not anchored and names the offending entry', function (): void {
        config()->set('app.trusted_hosts', ['example.com', '^clean.com$']);

        $check = findCheck((new ProductionSecurityCheck)(), 'TRUSTED_HOSTS');

        expect($check['status'])->toBe('fail')
            ->and($check['detail'])
            ->toContain('APP_TRUSTED_HOSTS')
            ->toContain('example.com');
    });

    it('fails for wildcard or localhost trusted hosts', function (array $hosts): void {
        config()->set('app.trusted_hosts', $hosts);

        $check = findCheck((new ProductionSecurityCheck)(), 'TRUSTED_HOSTS');

        expect($check['status'])->toBe('fail');
    })->with([
        'wildcard'  => [['^.*$']],
        'localhost' => [['^localhost$']],
        'loopback'  => [['^127\.0\.0\.1$']],
    ]);

    it('fails when the list is empty', function (): void {
        config()->set('app.trusted_hosts', []);

        $check = findCheck((new ProductionSecurityCheck)(), 'TRUSTED_HOSTS');

        expect($check['status'])->toBe('fail')
            ->and($check['detail'])->toContain('TRUSTED_HOSTS is empty');
    });
});

describe('rate limits', function (): void {
    it('fails for an invalid rate limit', function (string $key, mixed $value, string $check): void {
        config()->set($key, $value);

        $result = findCheck((new ProductionSecurityCheck)(), $check);

        expect($result['status'])->toBe('fail')
            ->and($result['detail'])->toContain($check)
            ->and($result['detail'])->toContain('positive integer');
    })->with([
        'non-numeric'    => ['rate-limiting.api.limit', 'sixty', 'RATE_LIMIT_API'],
        'empty string'   => ['rate-limiting.auth.limit_per_email', '', 'RATE_LIMIT_AUTH_PER_EMAIL'],
        'zero'           => ['rate-limiting.auth.limit_per_ip', 0, 'RATE_LIMIT_AUTH_PER_IP'],
        'negative'       => ['rate-limiting.authenticated.limit', -1, 'RATE_LIMIT_AUTHENTICATED'],
        'media upload'   => ['rate-limiting.media_upload.limit', 'ten', 'RATE_LIMIT_MEDIA_UPLOAD'],
        'media modifier' => ['rate-limiting.media_modifier.limit', 0, 'RATE_LIMIT_MEDIA_MODIFIER'],
    ]);

    it('passes for valid rate limits', function (): void {
        $checks = array_values(array_filter(
            (new ProductionSecurityCheck)(),
            fn (array $result): bool => str_starts_with($result['check'], 'RATE_LIMIT_'),
        ));

        expect($checks)->toHaveCount(6);

        foreach ($checks as $check) {
            expect($check['status'])->toBe('pass');
        }
    });
});

describe('log stack', function (): void {
    it('fails when the stack contains the single channel', function (): void {
        config()->set('logging.default', 'stack');
        config()->set('logging.channels.stack.channels', ['daily', 'single']);

        $check = findCheck((new ProductionSecurityCheck)(), 'LOG_CHANNEL');

        expect($check['status'])->toBe('fail')
            ->and($check['detail'])->toContain("contains 'single'");
    });

    it('passes when the stack has no single channel', function (): void {
        config()->set('logging.default', 'stack');
        config()->set('logging.channels.stack.channels', ['daily']);

        expect(findCheck((new ProductionSecurityCheck)(), 'LOG_CHANNEL')['status'])->toBe('pass');
    });
});

describe('allowlists and placeholders', function (): void {
    it('fails for a short base64 APP_KEY', function (): void {
        config()->set('app.key', 'base64:'.base64_encode('short'));

        expect(findCheck((new ProductionSecurityCheck)(), 'APP_KEY')['status'])->toBe('fail');
    });

    it('fails for unknown production drivers and placeholder mail addresses', function (string $key, mixed $value, string $checkName): void {
        config()->set($key, $value);

        expect(findCheck((new ProductionSecurityCheck)(), $checkName)['status'])->toBe('fail');
    })->with([
        'cache store'      => ['cache.default', 'unknown', 'CACHE_STORE'],
        'session driver'   => ['session.driver', 'cookie', 'SESSION_DRIVER'],
        'queue'            => ['queue.default', 'unknown', 'QUEUE_CONNECTION'],
        'mail mailer'      => ['mail.default', 'unknown', 'MAIL_MAILER'],
        'log channel'      => ['logging.default', 'unknown', 'LOG_CHANNEL'],
        'mail placeholder' => ['mail.from.address', 'hello@example.com', 'MAIL_FROM_ADDRESS'],
    ]);
});

it('passes for config-defined failover mailer and papertrail log channel', function (): void {
    config()->set('mail.default', 'failover');
    config()->set('logging.default', 'papertrail');

    expect(findCheck((new ProductionSecurityCheck)(), 'MAIL_MAILER')['status'])->toBe('pass')
        ->and(findCheck((new ProductionSecurityCheck)(), 'LOG_CHANNEL')['status'])->toBe('pass');
});

it('names unsafe trusted host patterns separately from unanchored patterns', function (): void {
    config()->set('app.trusted_hosts', ['^localhost$']);

    $check = findCheck((new ProductionSecurityCheck)(), 'TRUSTED_HOSTS');

    expect($check['status'])->toBe('fail')
        ->and($check['detail'])->toContain('unsafe pattern')
        ->and($check['detail'])->toContain('localhost');
});

describe('failure cases', function (): void {
    it('fails when misconfigured', function (string $configKey, string|bool|array|null $configValue, string $checkName): void {
        config()->set($configKey, $configValue);

        $result = (new ProductionSecurityCheck)();
        $check = findCheck($result, $checkName);

        expect($check['status'])->toBe('fail');
    })->with('securityFailCases');
});

describe('multiple failures', function (): void {
    it('returns multiple failures at once', function (): void {
        config()->set('app.debug', true);
        config()->set('app.env', 'local');
        config()->set('app.url', 'http://insecure.com');

        $result = (new ProductionSecurityCheck)();
        $failed = array_filter($result, fn (array $r): bool => $r['status'] === 'fail');

        expect($failed)->toHaveCount(3);
    });
});

/**
 * @param array<int, array{check: string, status: string, detail: string}> $results
 *
 * @return array{check: string, status: string, detail: string}
 */
function findCheck(array $results, string $name): array
{
    foreach ($results as $result) {
        if ($result['check'] === $name) {
            return $result;
        }
    }

    return ['check' => $name, 'status' => 'fail', 'detail' => 'not found'];
}
