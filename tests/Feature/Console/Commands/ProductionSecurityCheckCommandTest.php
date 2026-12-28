<?php

declare(strict_types=1);

use App\Console\Commands\ProductionSecurityCheckCommand;

covers(ProductionSecurityCheckCommand::class);

beforeEach(function (): void {
    config()->set('app.debug', false);
    config()->set('app.env', 'production');
    config()->set('app.url', 'https://example.com');
    config()->set('app.frontend_url', 'https://frontend.example.com');
    config()->set('app.trusted_hosts', ['^example\.com$']);
    config()->set('cache.default', 'redis');
    config()->set('session.driver', 'redis');
    config()->set('session.secure', true);
    config()->set('queue.default', 'redis');
    config()->set('mail.default', 'smtp');
    config()->set('mail.from.address', 'noreply@example.com');
    config()->set('logging.default', 'daily');
});

describe('security:check command', function (): void {
    it('runs security check and shows table', function (): void {
        artisanCommand($this, 'security:check')
            ->expectsOutputToContain('All production security checks passed')
            ->assertSuccessful();
    })->group('smoke');

    it('fails when the production configuration is unsafe', function (): void {
        config()->set('app.debug', true);

        artisanCommand($this, 'security:check')
            ->expectsOutputToContain('APP_DEBUG must be false in production')
            ->assertFailed();
    })->group('smoke');
});
