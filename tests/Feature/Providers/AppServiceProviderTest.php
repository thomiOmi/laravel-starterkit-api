<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;

describe('production security monitor', function (): void {
    it('does not stop the boot when a monitored value has the wrong type', function (): void {
        app()->detectEnvironment(fn (): string => 'production');
        config()->set('app.frontend_url');

        $records = [];
        Log::listen(function (MessageLogged $event) use (&$records): void {
            $records[] = $event;
        });

        expect(fn () => new AppServiceProvider($this->app)->boot())
            ->not->toThrow(Throwable::class);

        $error = array_find($records, fn (MessageLogged $event): bool => $event->level === 'error');

        expect($error)->toBeInstanceOf(MessageLogged::class)
            ->and($error?->message)->toBe('Production security monitor failed.')
            ->and($error?->context['exception'] ?? null)->toBe(InvalidArgumentException::class);
    });

    it('logs a warning for a failed check without stopping the boot', function (): void {
        app()->detectEnvironment(fn (): string => 'production');
        config()->set('app.debug', true);

        $records = [];
        Log::listen(function (MessageLogged $event) use (&$records): void {
            $records[] = $event;
        });

        expect(fn () => new AppServiceProvider($this->app)->boot())
            ->not->toThrow(Throwable::class);

        $warning = array_find($records, fn (MessageLogged $event): bool => $event->level === 'warning');

        expect($warning)->toBeInstanceOf(MessageLogged::class)
            ->and($warning?->message)->toStartWith('Production security check failed:')
            ->and($warning?->context)->toHaveKey('check')
            ->and($warning?->context)->toHaveKey('detail');
    });

    it('does not repeat production security warnings within the same application', function (): void {
        app()->detectEnvironment(fn (): string => 'production');
        config()->set('app.debug', true);

        $records = [];
        Log::listen(function (MessageLogged $event) use (&$records): void {
            $records[] = $event;
        });

        (new AppServiceProvider($this->app))->boot();
        (new AppServiceProvider($this->app))->boot();

        $warnings = array_filter(
            $records,
            fn (MessageLogged $event): bool => $event->level === 'warning'
                && ($event->context['check'] ?? null) === 'APP_DEBUG',
        );

        expect($warnings)->toHaveCount(1);
    });

    it('keeps the existing pass and warning behavior when every value is valid', function (): void {
        app()->detectEnvironment(fn (): string => 'production');
        config()->set([
            'app.debug'         => false,
            'app.env'           => 'production',
            'app.url'           => 'https://example.com',
            'app.frontend_url'  => 'https://frontend.example.com',
            'app.trusted_hosts' => ['^example\.com$'],
            'app.key'           => 'base64:'.base64_encode(random_bytes(32)),
            'cache.default'     => 'redis',
            'session.driver'    => 'redis',
            'session.secure'    => true,
            'session.same_site' => 'lax',
            'queue.default'     => 'redis',
            'mail.default'      => 'smtp',
            'mail.from.address' => 'noreply@example.com',
            'logging.default'   => 'daily',
        ]);

        $records = [];
        Log::listen(function (MessageLogged $event) use (&$records): void {
            $records[] = $event;
        });

        new AppServiceProvider($this->app)->boot();

        expect($records)->toBeEmpty();
    });
});
