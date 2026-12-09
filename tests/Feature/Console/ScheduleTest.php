<?php

declare(strict_types=1);

describe('scheduled tasks', function (): void {
    it('prunes failed queue jobs daily', function (): void {
        artisanCommand($this, 'schedule:list')
            ->expectsOutputToContain('queue:prune-failed --hours=168')
            ->assertSuccessful();
    });
});
