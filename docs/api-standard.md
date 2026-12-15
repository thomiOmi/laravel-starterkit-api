# API Standards

## Base URL

All endpoints: `/api/v1/{resource}/...`

## Authentication

```
Authorization: Bearer {token}
```

## Response Format

### Success (single resource)

`title` and `detail` are optional: `SuccessResponse` only includes them when the controller passes them.

```json
{
    "status": 200,
    "title": "OK",
    "detail": "User retrieved successfully.",
    "data": { ... }
}
```

### Success (paginated list)

`meta` follows the paginator type:

- Length-aware paginator: `current_page`, `last_page`, `per_page`, `total`, `has_more`
- Simple paginator: `current_page`, `per_page`, `has_more`
- Cursor paginator: `per_page`, `next_cursor`, `prev_cursor`, `has_more`

The default page size comes from `config/pagination.php` (`default_per_page`); the numbers below are an example.

```json
{
    "status": 200,
    "title": "OK",
    "detail": "Users retrieved successfully.",
    "data": [ ... ],
    "meta": {
        "current_page": 1,
        "last_page": 5,
        "per_page": 10,
        "total": 72,
        "has_more": true
    }
}
```

### Error (RFC 9457 ProblemResponse)

`ProblemResponse::toResponse()` always emits `type`, `title`, `status`, `detail`, and `timestamp`. `instance` and extension members such as `errors` appear only when they are set.

```json
{
    "type": "http://localhost/problems/validation-failed",
    "title": "Validation Failed",
    "status": 422,
    "detail": "The given data was invalid.",
    "timestamp": "2026-01-01T00:00:00.000000Z",
    "errors": {
        "email": ["The email field is required."]
    }
}
```

The `type` member is `{docs_url}/{slug}`. `docs_url` comes from `errors.docs_url` (`APP_ERROR_DOCS_URL`, default `APP_URL` + `/problems`) and the slug comes from `errors.types.{typeKey}` in `config/errors.php`.

Error types by status, derived from the exception handler in `bootstrap/app.php`:

| Status | typeKey | Slug | Title (en) | Raised by |
|--------|---------|------|------------|-----------|
| 400 | `bad_request` | `invalid-request-payload` | Bad Request | `InvalidArgumentException` |
| 401 | `unauthenticated` | `authentication-required` | Unauthenticated | `AuthenticationException` |
| 403 | `forbidden` | `access-denied` | Forbidden | `AccessDeniedHttpException`, `AuthorizationException`, `InvalidSignatureException` |
| 404 | `not_found` | `resource-not-found` | Not Found | `NotFoundHttpException`, `ModelNotFoundException` |
| 409 | `conflict` | `conflict` | Conflict | `ConflictHttpException` |
| 410 | `gone` | `resource-gone` | Gone | `AddDeprecationHeaders` middleware (`sunset` alias with `enforce` after the sunset date) |
| 422 | `validation` | `validation-failed` | Validation Failed | `ValidationException` |
| 429 | `rate_limited` | `rate-limit-exceeded` | Too Many Requests | `TooManyRequestsHttpException` |
| 500 | `internal_error` | `server-error` | Internal Server Error | Unhandled `Throwable` |
| other HTTP | `default` | `general-error` | HTTP status text | `HttpExceptionInterface` not matched above (for example 405) |

The last row is the fallback: it preserves the exception status code and uses the HTTP status text as the title. Titles come from `lang/{locale}/auth.php`, so they follow the `Accept-Language` header.

## Date Format

Model datetime fields serialize as `Y-m-d H:i:s` (e.g. `2026-04-23 15:19:09`) through `App\Concerns\FormatDate`.

Problem details are the exception: the `timestamp` member is ISO 8601 (`now()->toJSON()`), e.g. `2026-01-01T00:00:00.000000Z`.

## Locale

Set via `Accept-Language` header. Supported: `en` (default), `id`.

## Versioning

URL-prefixed (`/api/v1/`). Supported versions defined in `config/apiroute.php`. Unsupported versions return 404.
