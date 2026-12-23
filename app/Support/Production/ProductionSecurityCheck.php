<?php

declare(strict_types=1);

namespace App\Support\Production;

use App\Support\RateLimit;

/**
 * Validate environment configuration for production safety.
 *
 * Each check returns a 'pass' or 'fail' verdict so the caller can
 * surface results in a CLI table, monitoring endpoint, or CI gate.
 */
final readonly class ProductionSecurityCheck
{
    /**
     * @return array<int, array{check: string, status: string, detail: string}>
     */
    public function __invoke(): array
    {
        return [
            $this->checkAppDebug(),
            $this->checkAppEnv(),
            $this->checkAppUrl(),
            $this->checkFrontendUrl(),
            $this->checkTrustedHosts(),
            $this->checkAppKey(),
            $this->checkCacheStore(),
            $this->checkSessionDriver(),
            $this->checkQueueConnection(),
            $this->checkSessionSecureCookie(),
            $this->checkSessionSameSite(),
            $this->checkMailMailer(),
            $this->checkLogChannel(),
            ...$this->checkRateLimits(),
            $this->checkMailFromAddress(),
        ];
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function checkAppDebug(): array
    {
        $debug = config()->boolean('app.debug', true);

        return [
            'check'  => 'APP_DEBUG',
            'status' => $debug === false ? 'pass' : 'fail',
            'detail' => $debug === false
                ? 'APP_DEBUG is disabled'
                : 'APP_DEBUG must be false in production',
        ];
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function checkAppEnv(): array
    {
        $env = config()->string('app.env', 'production');

        return [
            'check'  => 'APP_ENV',
            'status' => $env === 'production' ? 'pass' : 'fail',
            'detail' => $env === 'production'
                ? 'APP_ENV is set to production'
                : "APP_ENV is '$env', expected 'production'",
        ];
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function checkAppUrl(): array
    {
        $url = config()->string('app.url', '');

        return [
            'check'  => 'APP_URL',
            'status' => str_starts_with($url, 'https://') ? 'pass' : 'fail',
            'detail' => str_starts_with($url, 'https://')
                ? 'APP_URL uses HTTPS'
                : "APP_URL '$url' must use HTTPS in production",
        ];
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function checkFrontendUrl(): array
    {
        $url = config()->string('app.frontend_url', '');

        return [
            'check'  => 'APP_FRONTEND_URL',
            'status' => str_starts_with($url, 'https://') ? 'pass' : 'fail',
            'detail' => str_starts_with($url, 'https://')
                ? 'APP_FRONTEND_URL uses HTTPS'
                : "APP_FRONTEND_URL '$url' must use HTTPS in production",
        ];
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function checkTrustedHosts(): array
    {
        $hosts = config()->array('app.trusted_hosts', []);

        // Config values are normally strings, but the check must not choke on
        // anything else: unanchored means "not an anchored pattern".
        $unanchored = [];
        foreach ($hosts as $host) {
            if (is_string($host) && (! str_starts_with($host, '^') || ! str_ends_with($host, '$'))) {
                $unanchored[] = $host;
            }
        }

        if ($unanchored !== []) {
            $offending = implode(', ', array_map(
                fn (string $host): string => "'".$host."'",
                array_slice($unanchored, 0, 3),
            ));

            return [
                'check'  => 'TRUSTED_HOSTS',
                'status' => 'fail',
                'detail' => sprintf(
                    "TRUSTED_HOSTS contains unanchored pattern(s) %s. APP_TRUSTED_HOSTS must be a comma-separated list of plain hostnames (e.g. app.example.com) that are anchored to '^app\\.example\\.com$' automatically; anchored patterns are only expected when overriding config('app.trusted_hosts') directly",
                    $offending,
                ),
            ];
        }

        return [
            'check'  => 'TRUSTED_HOSTS',
            'status' => $hosts !== [] ? 'pass' : 'fail',
            'detail' => $hosts !== []
                ? 'TRUSTED_HOSTS has '.count($hosts).' trusted host(s)'
                : 'TRUSTED_HOSTS is empty, at least one trusted host must be configured to prevent host header poisoning',
        ];
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function checkAppKey(): array
    {
        $key = config()->get('app.key');

        $isValid = is_string($key) && $key !== '' && str_starts_with($key, 'base64:') && strlen($key) > 7;

        return [
            'check'  => 'APP_KEY',
            'status' => $isValid ? 'pass' : 'fail',
            'detail' => $isValid
                ? 'APP_KEY is set and uses base64 format'
                : 'APP_KEY is missing, is the default placeholder, or is not in base64 format',
        ];
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function checkCacheStore(): array
    {
        $store = config()->string('cache.default', 'file');

        return [
            'check'  => 'CACHE_STORE',
            'status' => $store !== 'array' ? 'pass' : 'fail',
            'detail' => $store !== 'array'
                ? "CACHE_STORE is '$store'"
                : "CACHE_STORE is 'array', use redis or database in production",
        ];
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function checkSessionDriver(): array
    {
        $driver = config()->string('session.driver', 'file');

        return [
            'check'  => 'SESSION_DRIVER',
            'status' => $driver !== 'file' ? 'pass' : 'fail',
            'detail' => $driver !== 'file'
                ? "SESSION_DRIVER is '$driver'"
                : "SESSION_DRIVER is 'file', use redis or database in production",
        ];
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function checkQueueConnection(): array
    {
        $connection = config()->string('queue.default', 'sync');

        return [
            'check'  => 'QUEUE_CONNECTION',
            'status' => $connection !== 'sync' ? 'pass' : 'fail',
            'detail' => $connection !== 'sync'
                ? "QUEUE_CONNECTION is '$connection'"
                : "QUEUE_CONNECTION is 'sync', use redis or database in production",
        ];
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function checkSessionSecureCookie(): array
    {
        $secure = config('session.secure');

        $isSecure = $secure === true;

        return [
            'check'  => 'SESSION_SECURE_COOKIE',
            'status' => $isSecure ? 'pass' : 'fail',
            'detail' => $isSecure
                ? 'SESSION_SECURE_COOKIE is enabled'
                : 'SESSION_SECURE_COOKIE is disabled, must be true when using HTTPS',
        ];
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function checkSessionSameSite(): array
    {
        $sameSite = config()->string('session.same_site', 'lax');

        return [
            'check'  => 'SESSION_SAME_SITE',
            'status' => in_array($sameSite, ['lax', 'strict'], true) ? 'pass' : 'fail',
            'detail' => in_array($sameSite, ['lax', 'strict'], true)
                ? "SESSION_SAME_SITE is '$sameSite'"
                : "SESSION_SAME_SITE is '$sameSite', use lax or strict in production to mitigate CSRF",
        ];
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function checkMailMailer(): array
    {
        $mailer = config()->string('mail.default', 'log');

        return [
            'check'  => 'MAIL_MAILER',
            'status' => ! in_array($mailer, ['log', 'array'], true) ? 'pass' : 'fail',
            'detail' => ! in_array($mailer, ['log', 'array'], true)
                ? "MAIL_MAILER is '$mailer'"
                : "MAIL_MAILER is '$mailer', use smtp, ses, mailgun, etc. in production",
        ];
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function checkLogChannel(): array
    {
        $channel = config()->string('logging.default', 'stack');

        $stack = $channel === 'stack'
            ? config()->array('logging.channels.stack.channels', [])
            : [];

        $singleInStack = in_array('single', $stack, true);

        return [
            'check'  => 'LOG_CHANNEL',
            'status' => $channel !== 'single' && ! $singleInStack ? 'pass' : 'fail',
            'detail' => match (true) {
                $channel === 'single' => "LOG_CHANNEL is 'single', use 'daily' or 'stack' in production to prevent unbounded log files",
                $singleInStack        => "LOG_CHANNEL stack contains 'single', use 'daily' in production to prevent unbounded log files",
                default               => "LOG_CHANNEL is '$channel'",
            },
        ];
    }

    /**
     * Validate the RATE_LIMIT_* values.
     *
     * The limiters fall back to the defaults for invalid values, so a
     * mistyped limit must fail here instead of silently changing the limit.
     *
     * @return array<int, array{check: string, status: string, detail: string}>
     */
    private function checkRateLimits(): array
    {
        $configured = [
            'RATE_LIMIT_API'            => config('rate-limiting.api.limit'),
            'RATE_LIMIT_AUTH_PER_EMAIL' => config('rate-limiting.auth.limit_per_email'),
            'RATE_LIMIT_AUTH_PER_IP'    => config('rate-limiting.auth.limit_per_ip'),
            'RATE_LIMIT_AUTHENTICATED'  => config('rate-limiting.authenticated.limit'),
        ];

        $results = [];

        foreach ($configured as $variable => $value) {
            $limit = RateLimit::parse($value);

            $shown = json_encode($value);
            $shown = $shown === false ? gettype($value) : $shown;

            $results[] = [
                'check'  => $variable,
                'status' => $limit === null ? 'fail' : 'pass',
                'detail' => $limit === null
                    ? sprintf('%s must be a positive integer, got %s', $variable, $shown)
                    : sprintf('%s is %d', $variable, $limit),
            ];
        }

        return $results;
    }

    /**
     * @return array{check: string, status: string, detail: string}
     */
    private function checkMailFromAddress(): array
    {
        $address = config()->string('mail.from.address', '');

        return [
            'check'  => 'MAIL_FROM_ADDRESS',
            'status' => $address !== '' ? 'pass' : 'fail',
            'detail' => $address !== ''
                ? "MAIL_FROM_ADDRESS is '$address'"
                : 'MAIL_FROM_ADDRESS is not set',
        ];
    }
}
