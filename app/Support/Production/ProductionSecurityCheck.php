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
    private const array ALLOWED_CACHE_STORES = ['database', 'file', 'memcached', 'redis', 'dynamodb'];

    private const array ALLOWED_SESSION_DRIVERS = ['database', 'memcached', 'redis', 'dynamodb'];

    private const array ALLOWED_QUEUE_CONNECTIONS = ['database', 'beanstalkd', 'sqs', 'redis'];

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
        $unsafeHosts = [];
        foreach ($hosts as $host) {
            if (! is_string($host)) {
                continue;
            }

            if (! str_starts_with($host, '^') || ! str_ends_with($host, '$')) {
                $unanchored[] = $host;

                continue;
            }

            $plainHost = str_replace('\\', '', $host);
            $unsafe = preg_match('/(\*|\[|\]|\|)/', $host) === 1
                || str_contains($plainHost, 'localhost')
                || str_contains($plainHost, '127.0.0.1')
                || str_contains($plainHost, '::1');

            if ($unsafe) {
                $unsafeHosts[] = $host;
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

        if ($unsafeHosts !== []) {
            $offending = implode(', ', array_map(
                fn (string $host): string => "'".$host."'",
                array_slice($unsafeHosts, 0, 3),
            ));

            return [
                'check'  => 'TRUSTED_HOSTS',
                'status' => 'fail',
                'detail' => sprintf(
                    'TRUSTED_HOSTS contains unsafe pattern(s) %s. Wildcard and localhost patterns are not allowed in production.',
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

        $decoded = is_string($key) && str_starts_with($key, 'base64:')
            ? base64_decode(substr($key, 7), true)
            : false;

        $isValid = is_string($decoded) && strlen($decoded) === 32;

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
            'status' => in_array($store, self::ALLOWED_CACHE_STORES, true) ? 'pass' : 'fail',
            'detail' => in_array($store, self::ALLOWED_CACHE_STORES, true)
                ? "CACHE_STORE is '$store'"
                : "CACHE_STORE is '$store', use redis or database in production",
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
            'status' => in_array($driver, self::ALLOWED_SESSION_DRIVERS, true) ? 'pass' : 'fail',
            'detail' => in_array($driver, self::ALLOWED_SESSION_DRIVERS, true)
                ? "SESSION_DRIVER is '$driver'"
                : "SESSION_DRIVER is '$driver', use redis or database in production",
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
            'status' => in_array($connection, self::ALLOWED_QUEUE_CONNECTIONS, true) ? 'pass' : 'fail',
            'detail' => in_array($connection, self::ALLOWED_QUEUE_CONNECTIONS, true)
                ? "QUEUE_CONNECTION is '$connection'"
                : "QUEUE_CONNECTION is '$connection', use redis or database in production",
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
            'status' => in_array($mailer, $this->allowedMailers(), true) ? 'pass' : 'fail',
            'detail' => in_array($mailer, $this->allowedMailers(), true)
                ? "MAIL_MAILER is '$mailer'"
                : "MAIL_MAILER is '$mailer', use smtp, ses, postmark, or resend in production",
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

        $allowedChannels = $this->allowedLogChannels();
        $unknownInStack = collect($stack)->diff($allowedChannels)->all();
        $safe = in_array($channel, $allowedChannels, true)
            && ($channel !== 'stack' || ($stack !== [] && $unknownInStack === []));

        return [
            'check'  => 'LOG_CHANNEL',
            'status' => $safe ? 'pass' : 'fail',
            'detail' => match (true) {
                $channel === 'stack' && in_array('single', $stack, true) => "LOG_CHANNEL stack contains 'single', use 'daily' in production to prevent unbounded log files",
                $safe                                                    => "LOG_CHANNEL is '$channel'",
                default                                                  => "LOG_CHANNEL is '$channel', use 'daily' or a safe 'stack' in production to prevent unbounded log files",
            },
        ];
    }

    /**
     * Mailers defined in config minus the non-delivering transports.
     *
     * @return array<int, string>
     */
    private function allowedMailers(): array
    {
        return collect(array_keys(config()->array('mail.mailers', [])))
            ->reject(fn (string $mailer): bool => in_array($mailer, ['log', 'array'], true))
            ->values()
            ->all();
    }

    /**
     * Log channels defined in config minus unbounded and discarding channels.
     *
     * @return array<int, string>
     */
    private function allowedLogChannels(): array
    {
        return collect(array_keys(config()->array('logging.channels', [])))
            ->reject(fn (string $channel): bool => in_array($channel, ['single', 'null'], true))
            ->values()
            ->all();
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
            'RATE_LIMIT_MEDIA_UPLOAD'   => config('rate-limiting.media_upload.limit'),
            'RATE_LIMIT_MEDIA_MODIFIER' => config('rate-limiting.media_modifier.limit'),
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
            'status' => $address !== '' && $address !== 'hello@example.com' ? 'pass' : 'fail',
            'detail' => $address !== '' && $address !== 'hello@example.com'
                ? "MAIL_FROM_ADDRESS is '$address'"
                : "MAIL_FROM_ADDRESS is '$address', set a real production sender address",
        ];
    }
}
