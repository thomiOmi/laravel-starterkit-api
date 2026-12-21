<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use Modules\Media\Jobs\GenerateConversionJob;

/*
|--------------------------------------------------------------------------
| Redis driver integration
|--------------------------------------------------------------------------
|
| Runs in the dedicated Redis CI job, which sets CACHE_STORE,
| QUEUE_CONNECTION, and SESSION_DRIVER to redis. The whole suite cannot run
| with Redis, because its state survives between tests while array stores
| reset. This file checks the drivers on their own instead.
|
*/

it('round-trips cache and queue through redis when configured', function (): void {
    if (config('cache.default') !== 'redis') {
        $this->markTestSkipped('Set CACHE_STORE, QUEUE_CONNECTION, and SESSION_DRIVER to redis to run this check.');
    }

    expect(config('queue.default'))->toBe('redis')
        ->and(config('session.driver'))->toBe('redis');

    Cache::put('redis-integration-check', 'cached', 60);
    expect(Cache::get('redis-integration-check'))->toBe('cached');
    Cache::forget('redis-integration-check');

    $queue = Queue::connection('redis');
    $before = $queue->size();

    $queue->push(new GenerateConversionJob(str_repeat('0', 26), 'thumb'));
    expect($queue->size())->toBe($before + 1);

    $queue->clear();
});
