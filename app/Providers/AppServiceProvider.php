<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Identity;
use App\Enums\RoleEnum;
use App\Models\Sanctum\PersonalAccessToken;
use App\Support\Production\ProductionSecurityCheck;
use App\Support\RateLimit;
use Carbon\CarbonImmutable;
use Composer\InstalledVersions;
use Illuminate\Auth\Notifications\ResetPassword;
use Illuminate\Auth\Notifications\VerifyEmail;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\DevCommands;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Facades\Date;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;
use Illuminate\Support\Str;
use Illuminate\Support\Uri;
use Illuminate\Validation\Rules\Password;
use Laravel\Sanctum\Sanctum;
use RuntimeException;
use Throwable;

/**
 * Central application configuration hub.
 *
 * Registers rate limiters, auth defaults (email verification, password reset),
 * the SuperAdmin gate, production security monitoring, and immutable date
 * handling.
 */
class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        Sanctum::usePersonalAccessTokenModel(PersonalAccessToken::class);

        $this->configureDevCommands();

        $this->configureTrustedProxies();

        $this->configureDefaults();

        $this->configureRateLimiting();

        $this->configureSuperAdminGate();

        $this->configureEmailVerificationUrl();

        $this->configureEmailVerificationMail();

        $this->configurePasswordResetMail();

        $this->monitorProductionSecurity();
    }

    /**
     * Customize the default dev processes (server, queue, logs) via DevCommands.
     *
     * @see https://laravel.com/docs/13.x/artisan#customizing-dev-processes
     * @see https://github.com/laravel/framework/blob/13.x/src/Illuminate/Foundation/DevCommands.php
     *
     * Uses the host/port from `app.url` for the server. On Windows the `logs`
     * process (Pail) is automatically excluded because pcntl_fork is unavailable.
     */
    protected function configureDevCommands(): void
    {
        if (! $this->app->environment('local')) {
            return;
        }

        DevCommands::except('vite');

        $url = config()->string('app.url', 'http://localhost');

        DevCommands::artisan(sprintf(
            'serve --host=%s --port=%s',
            parse_url($url, PHP_URL_HOST) ?? 'localhost',
            parse_url($url, PHP_URL_PORT) ?? '8000',
        ), 'server');
        DevCommands::artisan('queue:listen --tries=1 --timeout=0', 'queue');

        if (function_exists('pcntl_fork') && InstalledVersions::isInstalled('laravel/pail')) {
            DevCommands::artisan('pail --timeout=0', 'logs');
        }
    }

    /**
     * Trust the reverse proxies listed in app.trusted_proxies.
     *
     * TrustProxies::at() takes a concrete value, and the middleware callback in
     * bootstrap/app.php runs before the configuration is loaded, so the value
     * is applied here, where config() is available, instead.
     */
    protected function configureTrustedProxies(): void
    {
        /** @var array<int, string> $proxies */
        $proxies = config()->array('app.trusted_proxies', []);

        TrustProxies::at(in_array('*', $proxies, true) ? '*' : $proxies);
    }

    /**
     * Configure default behaviors for production-ready applications.
     */
    protected function configureDefaults(): void
    {
        Date::use(CarbonImmutable::class);

        Model::shouldBeStrict(! app()->isProduction());

        // Every polymorphic target must have a morph alias, so raw class
        // names are never persisted into *_type columns.
        Relation::requireMorphMap();

        FormRequest::failOnUnknownFields(! app()->isProduction());

        DB::prohibitDestructiveCommands(
            app()->isProduction(),
        );

        Password::defaults(
            fn (): ?Password => app()->isProduction()
            ? Password::min(12)
                ->mixedCase()
                ->letters()
                ->numbers()
                ->symbols()
                ->uncompromised()
            : null,
        );
    }

    /**
     * Define API rate limiters for the api, auth, and authenticated routes.
     *
     * Configured limits are validated here: an invalid value falls back to
     * the default instead of turning into a zero limit, which would reject
     * every request after the first one in each window.
     */
    protected function configureRateLimiting(): void
    {
        RateLimiter::for('api', function (Request $request) {
            $limit = RateLimit::resolve(config('rate-limiting.api.limit'), RateLimit::API);

            return Limit::perMinute($limit)
                ->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('auth', function (Request $request): array {
            $perEmail = RateLimit::resolve(config('rate-limiting.auth.limit_per_email'), RateLimit::AUTH_PER_EMAIL);
            $perIp = RateLimit::resolve(config('rate-limiting.auth.limit_per_ip'), RateLimit::AUTH_PER_IP);

            // Guard against array input: the key must be a string. Normalize it
            // the same way LoginRequest does, so case and whitespace variants
            // share one per-email bucket instead of bypassing the limit.
            $email = $request->input('email');
            $emailKey = is_string($email) && trim($email) !== ''
                ? Str::lower(trim($email))
                : ($request->ip() ?? 'unknown');

            return [
                Limit::perMinute($perEmail)
                    ->by($emailKey),
                Limit::perMinute($perIp)
                    ->by($request->ip()),
            ];
        });

        RateLimiter::for('authenticated', function (Request $request) {
            $limit = RateLimit::resolve(config('rate-limiting.authenticated.limit'), RateLimit::AUTHENTICATED);

            return Limit::perMinute($limit)
                ->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('media-upload', function (Request $request) {
            $limit = RateLimit::resolve(config('rate-limiting.media_upload.limit'), RateLimit::MEDIA_UPLOAD);

            return Limit::perMinute($limit)
                ->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('media-modifier', function (Request $request) {
            $limit = RateLimit::resolve(config('rate-limiting.media_modifier.limit'), RateLimit::MEDIA_MODIFIER);

            return Limit::perMinute($limit)
                ->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('password-confirm', function (Request $request) {
            return Limit::perMinute(RateLimit::PASSWORD_CONFIRM)
                ->by($request->user()?->id ?: $request->ip());
        });
    }

    /**
     * Grant SuperAdmin unrestricted access via Gate::before.
     *
     * Returning null allows other policies to decide when the user
     * does not have the SuperAdmin role.
     */
    protected function configureSuperAdminGate(): void
    {
        Gate::before(fn (Identity $user, string $ability): ?true => $user->hasRole(RoleEnum::SuperAdmin->value) ? true : null);
    }

    /**
     * The configured frontend base URI (scheme + host + port).
     */
    protected function frontendUri(): Uri
    {
        return Uri::of(config()->string('app.frontend_url', 'http://localhost:5173'));
    }

    /**
     * Customize the signed email verification URL for the SPA frontend.
     *
     * The signed URL is generated with a configurable expiration, then
     * merged with the user id/hash and forwarded to the frontend app.
     */
    protected function configureEmailVerificationUrl(): void
    {
        VerifyEmail::createUrlUsing(function (Identity $notifiable): string {
            $expire = config()->integer('auth.verification.expire', 60);

            $params = [
                'id'   => $notifiable->getAuthIdentifier(),
                'hash' => sha1($notifiable->getEmailForVerification()),
            ];

            $signedUri = Uri::temporarySignedRoute(
                'api.v1.iam.auth.verification.verify',
                now()->addMinutes($expire),
                $params,
            );

            $frontend = $this->frontendUri();
            $scheme = $frontend->scheme();
            $host = $frontend->host();

            throw_if($scheme === null || $host === null, RuntimeException::class, 'The "app.frontend_url" config value must be an absolute URL with a scheme and host.');

            return (string) $signedUri
                ->withScheme($scheme)
                ->withHost($host)
                ->withPort($frontend->port())
                ->withPath('/verify-email')
                ->withQuery($params);
        });
    }

    /**
     * Customize the email verification notification message.
     */
    protected function configureEmailVerificationMail(): void
    {
        VerifyEmail::toMailUsing(fn (mixed $notifiable, string $url): MailMessage => (new MailMessage)
            ->subject(__('auth.email_verify_subject'))
            ->line(__('auth.email_verify_line'))
            ->action(__('auth.email_verify_action'), $url)
            ->line(__('auth.email_verify_footer')));
    }

    /**
     * Customize the password reset notification message.
     */
    protected function configurePasswordResetMail(): void
    {
        ResetPassword::toMailUsing(function (mixed $notifiable, string $token): MailMessage {
            $url = $this->frontendPasswordResetUrl($token, $notifiable);

            $expire = config()->integer(
                'auth.passwords.'.config()->string('auth.defaults.passwords').'.expire',
                60,
            );

            return (new MailMessage)
                ->subject(__('auth.password_reset_subject'))
                ->line(__('auth.password_reset_line'))
                ->action(__('auth.password_reset_action'), $url)
                ->line(__('auth.password_reset_expire', ['count' => $expire]))
                ->line(__('auth.password_reset_footer'));
        });
    }

    /**
     * Build the frontend password reset URL with the token and an encoded email.
     */
    protected function frontendPasswordResetUrl(string $token, mixed $user): string
    {
        $params = ['token' => $token];

        if ($user instanceof Identity) {
            $params['email'] = $user->getEmailForPasswordReset();
        }

        return (string) $this->frontendUri()
            ->withPath('/reset-password')
            ->withQuery($params);
    }

    /**
     * Log warnings for any production security misconfiguration.
     *
     * Never aborts: a failing check, including a typed config value with the
     * wrong type, is logged and the application keeps serving traffic. Use
     * the `security:check` Artisan command as a CI/CD gate.
     */
    protected function monitorProductionSecurity(): void
    {
        if (! app()->isProduction() || app()->bound('app.production_security_monitored')) {
            return;
        }

        app()->instance('app.production_security_monitored', true);

        try {
            $check = new ProductionSecurityCheck;

            foreach ($check() as $result) {
                if ($result['status'] === 'fail') {
                    Log::warning("Production security check failed: {$result['check']}", [
                        'check'  => $result['check'],
                        'detail' => $result['detail'],
                    ]);
                }
            }
        } catch (Throwable $throwable) {
            $this->reportProductionSecurityFailure($throwable);
        }
    }

    /**
     * Report a monitor failure without letting logging take the app down.
     *
     * The log channel itself may be the broken configuration (for example an
     * invalid LOG_CHANNEL), so a second failure while logging is swallowed.
     */
    protected function reportProductionSecurityFailure(Throwable $exception): void
    {
        try {
            Log::error('Production security monitor failed.', [
                'exception' => $exception::class,
                'message'   => $exception->getMessage(),
            ]);
        } catch (Throwable) {
            // Never let observability failures break the request lifecycle.
        }
    }
}
