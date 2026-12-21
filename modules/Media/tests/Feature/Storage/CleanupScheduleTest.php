<?php

declare(strict_types=1);

use Illuminate\Console\Scheduling\Event;
use Illuminate\Support\Facades\Schedule;

describe('console schedule', function (): void {
    it('schedules a daily dry-run of media:cleanup', function (): void {
        $event = collect(Schedule::events())
            ->first(fn (Event $scheduled): bool => str_contains((string) ($scheduled->command ?? ''), 'media:cleanup'));

        throw_unless($event instanceof Event, RuntimeException::class, 'media:cleanup is not scheduled.');

        expect($event->expression)->toBe('0 3 * * *')
            ->and($event->withoutOverlapping)->toBeTrue()
            ->and((string) $event->command)->toContain('--prune-derived')
            ->and((string) $event->command)->toContain('--force-prune-derived');
    });
});
