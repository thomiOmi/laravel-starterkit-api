# Rate Limiting

Tiered rate limiting configured in `config/rate-limiting.php` and `AppServiceProvider::configureRateLimiting()`. Auth-specific details for the `auth` tier (login/register) are in the sections below; the IAM endpoint table in [`modules/IAM/README.md`](../modules/IAM/README.md#endpoints) lists which routes use `throttle:auth`.

## Tiers

| Limiter | Default Limit | Applied To | Key |
|---------|--------------|------------|-----|
| `auth` | 5/min per email + 10/min per IP | Register, Login, Forgot/Reset Password | Separate per-email (trimmed + lowercased) and per-IP buckets; both must pass |
| `authenticated` | 120/min | Routes in the `auth:sanctum` + `throttle:authenticated` group | User ID or IP |
| `api` | 60/min | General API (CRUD, verify email, social) | User ID or IP |

The `auth` limiter normalizes the email key with trim + lowercase, so case and whitespace variants of one address share a single per-email bucket.

## Configuration (.env)

```
RATE_LIMIT_API=60
RATE_LIMIT_AUTH_PER_EMAIL=5
RATE_LIMIT_AUTH_PER_IP=10
RATE_LIMIT_AUTHENTICATED=120
```

All rate limits use a 1-minute decay window.

## Invalid values

Values are validated when a limiter runs (`App\Support\RateLimit`). Anything that is not a positive integer - non-numeric text, an empty value, `0` or a negative number - is ignored and the limiter uses the default from `config/rate-limiting.php`.

`0` does not disable throttling: with a zero limit the first request in a window passes and every following request gets `429` until the window resets. The same happens with a negative limit. In production, `php artisan security:check` reports each invalid value as a failure, and the boot-time monitor logs a warning.

## Response Format

When rate limited, returns a `ProblemResponse` (RFC 9457) with status 429:

```json
{
    "type": "http://localhost/problems/rate-limit-exceeded",
    "title": "Too Many Requests",
    "status": 429,
    "detail": "You have exceeded the request rate limit. Please try again later.",
    "timestamp": "2026-01-01T00:00:00.000000Z"
}
```

The `type` member is `{errors.docs_url}/{slug}` (see `docs/api-standard.md`). The response also carries `Retry-After`, `X-RateLimit-Limit`, `X-RateLimit-Remaining`, and `X-RateLimit-Reset` headers, asserted in `tests/Feature/RateLimitHeadersTest.php`.
