<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Payloads\IdempotencyPayload;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Protects mutating API endpoints against duplicate submissions using
 * idempotency keys. Compliant with standard Idempotency-Key header usage.
 *
 * - Replays with matching key and body return the stored response.
 * - Replays with mismatched body return 409 Conflict.
 * - Only 2xx responses are cached; redirects and failed requests can be retried.
 */
final readonly class HandleIdempotentRequests
{
    /** @var string The incoming request header that carries the idempotency key. */
    private const string HEADER_NAME = 'Idempotency-Key';

    /**
     * Handle an incoming request.
     *
     * Idempotency is only enforced for POST, PUT, PATCH, and DELETE.
     * Requests without an Idempotency-Key header pass through untouched.
     *
     * @param Closure(Request): Response $next
     *
     * @throws ValidationException   If the idempotency key is not a valid UUID.
     * @throws ConflictHttpException If the key was previously used with a different body, or a lock could not be acquired.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! in_array($request->getMethod(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            return $next($request);
        }

        $key = $request->headers->get(self::HEADER_NAME);

        if (blank($key)) {
            return $next($request);
        }

        if (! Str::isUuid($key, version: 4)) {
            throw ValidationException::withMessages([
                'idempotency_key' => [__('general.idempotency_invalid')],
            ]);
        }

        $cacheKey = $this->resolveCacheKey($request, $key);
        $bodyHash = $this->resolveBodyHash($request);

        if ($bodyHash === null) {
            return $next($request);
        }

        $stored = Cache::get($cacheKey);

        if (is_array($stored)) {
            if (! IdempotencyPayload::isValidArray($stored)) {
                Cache::forget($cacheKey);
            } else {
                return $this->resolveStored(
                    IdempotencyPayload::fromArray($stored),
                    $bodyHash,
                    $key,
                );
            }
        }

        $lock = Cache::lock(
            "$cacheKey:lock",
            config()->integer('idempotency.lock_timeout', 30),
        );

        try {
            $lock->block(config()->integer('idempotency.wait_timeout', 10));
        } catch (LockTimeoutException) {
            throw $this->conflict();
        }

        try {
            $stored = Cache::get($cacheKey);

            if (is_array($stored) && IdempotencyPayload::isValidArray($stored)) {
                return $this->resolveStored(
                    IdempotencyPayload::fromArray($stored),
                    $bodyHash,
                    $key,
                );
            }

            $response = $next($request);

            $this->storeResponse($cacheKey, $response, $bodyHash);

            return $response;
        } finally {
            $lock->release();
        }
    }

    /**
     * Compute a SHA-256 hash of the raw request body.
     *
     * Returns null when the body exceeds the allowed size limit to prevent
     * memory exhaustion attacks.
     *
     * @return string|null The body hash, or null if the body is too large.
     */
    private function resolveBodyHash(Request $request): ?string
    {
        $maxBytes = config()->integer('idempotency.max_body_size', 1048576);
        $contentLength = $request->headers->get('Content-Length');

        if (is_string($contentLength) && ctype_digit($contentLength) && (int) $contentLength > $maxBytes) {
            return null;
        }

        $stream = $request->getContent(true);

        if (! is_resource($stream)) {
            $content = $request->getContent() ?: '';

            return strlen($content) > $maxBytes ? null : hash('sha256', $content);
        }

        $context = hash_init('sha256');
        $length = 0;

        try {
            while (! feof($stream)) {
                $chunk = fread($stream, 65536);

                if ($chunk === false) {
                    return null;
                }

                $length += strlen($chunk);

                if ($length > $maxBytes) {
                    return null;
                }

                hash_update($context, $chunk);
            }
        } finally {
            // Do not close the request input stream. Rewind seekable streams so
            // downstream handlers can read the body again in this request.
            if (stream_get_meta_data($stream)['seekable']) {
                @rewind($stream);
            }
        }

        return hash_final($context);
    }

    /**
     * Reconstruct a cached response or throw a conflict if the body changed.
     *
     * @param IdempotencyPayload $stored   The cached response payload.
     * @param string             $bodyHash The hash of the current request body.
     * @param string             $key      The original idempotency key (for response headers).
     *
     * @throws ConflictHttpException If the stored body hash does not match.
     */
    private function resolveStored(IdempotencyPayload $stored, string $bodyHash, string $key): Response
    {
        if (! hash_equals($stored->bodyHash, $bodyHash)) {
            throw $this->conflict();
        }

        $response = response($stored->body, $stored->status, ['Content-Type' => $stored->contentType]);
        $response->headers->set('Idempotency-Replayed', 'true');
        $response->headers->set(self::HEADER_NAME, $key);

        return $response;
    }

    /**
     * Cache a successful response so it can be replayed later.
     *
     * Only 2xx responses are stored. Redirects are skipped because their
     * Location header cannot be replayed from status and body alone. Streamed
     * and file responses are also ignored, as are oversized bodies.
     *
     * @param string   $cacheKey The cache key under which to store the response.
     * @param Response $response The response returned by the application.
     * @param string   $bodyHash The hash of the request body that produced this response.
     */
    private function storeResponse(string $cacheKey, Response $response, string $bodyHash): void
    {
        if (! $response->isSuccessful()) {
            return;
        }

        if ($response instanceof StreamedResponse || $response instanceof BinaryFileResponse) {
            return;
        }

        $body = $response->getContent() ?: '';

        if (strlen($body) > config()->integer('idempotency.max_response_size', 2097152)) {
            return;
        }

        Cache::put($cacheKey, new IdempotencyPayload(
            status: $response->getStatusCode(),
            body: $body,
            contentType: $response->headers->get('Content-Type') ?? 'application/json',
            bodyHash: $bodyHash,
        )->toArray(), config()->integer('idempotency.ttl', 86400));
    }

    /**
     * Create a conflict exception for idempotency violations.
     */
    private function conflict(): ConflictHttpException
    {
        return new ConflictHttpException(__('general.idempotency_conflict'));
    }

    /**
     * Build the cache key from request context.
     *
     * The key scope includes HTTP method, path, normalized query, authenticated
     * user identifier, and the idempotency key itself to prevent cross-user replay.
     *
     * @param string $key The idempotency key provided by the client.
     *
     * @return string The hashed cache key.
     */
    private function resolveCacheKey(Request $request, string $key): string
    {
        $identifier = $request->user()?->id ?: 'guest';

        $scope = [
            $request->getMethod(),
            $request->path(),
            $identifier,
            Str::lower($key),
        ];

        $query = $request->query();

        if ($query !== []) {
            $scope[] = $this->normalizeQuery($query);
        }

        return 'idempotency:'.hash('sha256', implode('|', $scope));
    }

    /**
     * Normalize query parameters so key order does not change the cache key.
     *
     * @param array<mixed> $query
     */
    private function normalizeQuery(array $query): string
    {
        ksort($query);

        foreach ($query as $name => $value) {
            if (is_array($value)) {
                $query[$name] = $this->normalizeQuery($value);
            }
        }

        return http_build_query($query);
    }
}
