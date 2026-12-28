<?php

declare(strict_types=1);

use App\Http\Middleware\HandleIdempotentRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Modules\IAM\Database\Factories\UserFactory;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Http\Middleware\RecordingArrayStoreSpy;

covers(HandleIdempotentRequests::class);

/**
 * Make the recording store the default cache for the current test.
 */
function useRecordingCacheStore(): RecordingArrayStoreSpy
{
    $store = new RecordingArrayStoreSpy;

    config()->set('cache.stores.recording', ['driver' => 'recording']);
    config()->set('cache.default', 'recording');

    Cache::extend('recording', fn (): RecordingArrayStoreSpy => $store);

    return $store;
}

/**
 * Return the first cache key recorded by the store.
 *
 * @throws LogicException When the middleware stored nothing.
 */
function firstRecordedCacheKey(RecordingArrayStoreSpy $store): string
{
    return $store->writtenKeys[0] ?? throw new LogicException('The middleware did not cache the response.');
}

beforeEach(function (): void {
    Route::middleware(['auth:sanctum', 'idempotency'])->post('/_test/idempotency', fn (): JsonResponse => response()->json([
        'timestamp' => now()->toDateTimeString(),
        'random'    => random_int(1, 999999),
    ]));
});

describe('replay behavior', function (): void {
    it('stores and replays with correct headers and identical body', function (): void {
        loginAsUser();

        $key = (string) Str::uuid();

        $first = $this->postJson('/_test/idempotency', [], ['Idempotency-Key' => $key]);

        $first->assertOk()
            ->assertHeaderMissing('Idempotency-Replayed')
            ->assertHeaderMissing('Idempotency-Key')
            ->assertJsonPath('timestamp', fn ($ts): bool => filled($ts))
            ->assertJsonPath('random', fn ($r): bool => is_int($r));

        $replay = $this->postJson('/_test/idempotency', [], ['Idempotency-Key' => $key]);

        $replay->assertOk()
            ->assertHeader('Idempotency-Replayed', 'true')
            ->assertHeader('Idempotency-Key', $key)
            ->assertJsonPath('timestamp', $first->json('timestamp'))
            ->assertJsonPath('random', $first->json('random'));
    });

    it('does not replay the same key when query parameters differ', function (): void {
        loginAsUser();

        $key = (string) Str::uuid();

        $first = $this->postJson('/_test/idempotency?mode=a', [], ['Idempotency-Key' => $key]);
        $second = $this->postJson('/_test/idempotency?mode=b', [], ['Idempotency-Key' => $key]);
        $replay = $this->postJson('/_test/idempotency?mode=a', [], ['Idempotency-Key' => $key]);

        $first->assertOk()->assertHeaderMissing('Idempotency-Replayed');
        $second->assertOk()->assertHeaderMissing('Idempotency-Replayed');
        $replay->assertOk()
            ->assertHeader('Idempotency-Replayed', 'true')
            ->assertJsonPath('random', fn ($random): bool => $random === $first->json('random'));
    });

    it('returns 409 when key reused with different body', function (): void {
        loginAsUser();

        $key = (string) Str::uuid();

        $this->postJson('/_test/idempotency', ['foo' => 'bar'], ['Idempotency-Key' => $key])
            ->assertOk();

        $response = $this->postJson('/_test/idempotency', ['foo' => 'baz'], ['Idempotency-Key' => $key]);

        assertProblemResponse($response, Response::HTTP_CONFLICT, 'conflict');

        $response->assertHeaderMissing('Idempotency-Replayed')
            ->assertJsonPath('status', Response::HTTP_CONFLICT)
            ->assertJsonPath('type', fn (string $type): bool => str_contains($type, 'conflict'));
    });

    it('does not cache failed responses so retry succeeds', function (): void {
        loginAsUser();

        Route::middleware(['auth:sanctum', 'idempotency'])->post('/_test/idempotency-fail', function (): JsonResponse {
            if (request('fail')) {
                return response()->json(['error' => 'bad'], 422);
            }

            return response()->json(['ok' => true]);
        });

        $key = (string) Str::uuid();

        $this->postJson('/_test/idempotency-fail', ['fail' => true], ['Idempotency-Key' => $key])
            ->assertUnprocessable();

        $retry = $this->postJson('/_test/idempotency-fail', ['fail' => false], ['Idempotency-Key' => $key]);

        $retry->assertOk()
            ->assertHeaderMissing('Idempotency-Replayed')
            ->assertJsonPath('ok', true);
    });

    it('stores and replays 201 created responses', function (): void {
        loginAsUser();

        Route::middleware(['auth:sanctum', 'idempotency'])->post('/_test/idempotency-create', fn (): JsonResponse => response()->json(['created' => true], 201));

        $key = (string) Str::uuid();

        $first = $this->postJson('/_test/idempotency-create', [], ['Idempotency-Key' => $key]);

        $first->assertCreated()
            ->assertHeaderMissing('Idempotency-Replayed')
            ->assertJsonPath('created', true);

        $replay = $this->postJson('/_test/idempotency-create', [], ['Idempotency-Key' => $key]);

        $replay->assertCreated()
            ->assertHeader('Idempotency-Replayed', 'true')
            ->assertJsonPath('created', $first->json('created'));
    });

    it('forgets a corrupt cached entry and executes the request fresh', function (): void {
        loginAsUser();

        $store = useRecordingCacheStore();
        $key = (string) Str::uuid();

        $this->postJson('/_test/idempotency', [], ['Idempotency-Key' => $key])->assertOk();

        $cacheKey = firstRecordedCacheKey($store);

        $store->put($cacheKey, [
            'status'       => 'not-an-int',
            'body'         => '{}',
            'content_type' => 'application/json',
            'body_hash'    => 'deadbeef',
        ], 3600);

        $response = $this->postJson('/_test/idempotency', [], ['Idempotency-Key' => $key]);

        $response->assertOk()
            ->assertHeaderMissing('Idempotency-Replayed')
            ->assertJsonPath('timestamp', fn ($ts): bool => filled($ts));

        $replaced = $store->get($cacheKey);
        $status = is_array($replaced) ? $replaced['status'] : null;

        expect($replaced)->toBeArray()
            ->and($status)->toBe(Response::HTTP_OK);
    });

    it('does not replay entries whose status is outside the cached 2xx/3xx range', function (): void {
        loginAsUser();

        $store = useRecordingCacheStore();
        $key = (string) Str::uuid();

        $this->postJson('/_test/idempotency', [], ['Idempotency-Key' => $key])->assertOk();

        $cacheKey = firstRecordedCacheKey($store);

        $store->put($cacheKey, [
            'status'       => 500,
            'body'         => '{"error":"stale"}',
            'content_type' => 'application/json',
            'body_hash'    => hash('sha256', ''),
        ], 3600);

        $response = $this->postJson('/_test/idempotency', [], ['Idempotency-Key' => $key]);

        $response->assertOk()
            ->assertHeaderMissing('Idempotency-Replayed')
            ->assertJsonPath('timestamp', fn ($ts): bool => filled($ts));
    });
});

describe('user scope isolation', function (): void {
    it('prevents cross-user replay with the same key', function (): void {
        loginAsUser();

        $key = (string) Str::uuid();

        $this->postJson('/_test/idempotency', [], ['Idempotency-Key' => $key])->assertOk();

        $userB = UserFactory::new()->createOne();
        $this->actingAs($userB);

        $this->postJson('/_test/idempotency', [], ['Idempotency-Key' => $key])
            ->assertOk()
            ->assertHeaderMissing('Idempotency-Replayed');
    });

    it('isolates guest requests from authenticated requests', function (): void {
        Route::middleware(['idempotency'])->post('/_test/idempotency-guest', fn (): JsonResponse => response()->json(['guest' => true]));

        $key = (string) Str::uuid();

        $this->postJson('/_test/idempotency-guest', [], ['Idempotency-Key' => $key])->assertOk();

        $user = UserFactory::new()->createOne();
        $this->actingAs($user);

        $this->postJson('/_test/idempotency-guest', [], ['Idempotency-Key' => $key])
            ->assertOk()
            ->assertHeaderMissing('Idempotency-Replayed');
    });
});
