<?php

declare(strict_types=1);

use App\Providers\AppServiceProvider;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Facades\Log;
use Illuminate\View\FileViewFinder;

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

    it('keeps the existing pass and warning behavior when every value is valid', function (): void {
        app()->detectEnvironment(fn (): string => 'production');
        config()->set([
            'app.debug' => false,
            'app.env' => 'production',
            'app.url' => 'https://example.com',
            'app.frontend_url' => 'https://frontend.example.com',
            'app.trusted_hosts' => ['^example\.com$'],
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'cache.default' => 'redis',
            'session.driver' => 'redis',
            'session.secure' => true,
            'session.same_site' => 'lax',
            'queue.default' => 'redis',
            'mail.default' => 'smtp',
            'mail.from.address' => 'noreply@example.com',
            'logging.default' => 'daily',
        ]);

        $records = [];
        Log::listen(function (MessageLogged $event) use (&$records): void {
            $records[] = $event;
        });

        new AppServiceProvider($this->app)->boot();

        expect($records)->toBeEmpty();
    });
});

describe('view paths', function (): void {
    it('only keeps registered view paths that exist', function (): void {
        $finder = view()->getFinder();

        throw_unless($finder instanceof FileViewFinder, RuntimeException::class, 'Expected the file view finder.');

        $paths = $finder->getPaths();

        foreach ($finder->getHints() as $hints) {
            foreach ($hints as $hint) {
                if (is_string($hint)) {
                    $paths[] = $hint;
                }
            }
        }

        expect($paths)->not->toBeEmpty()
            ->and(array_values(array_filter($paths, fn (string $path): bool => ! is_dir($path))))->toBeEmpty();
    });
});
