---
paths:
  - 'bootstrap/app.php'
  - 'modules/*/app/Actions/**'
  - 'modules/*/app/Http/Controllers/**'
---

# Error Handling & Exception Helpers

## Goal

Exceptions are rendered as RFC 9457 `ProblemResponse` by the handler in `bootstrap/app.php`.

## Rules

1. HTTP layer (controllers, middleware, requests): `abort`/`abort_if`/`abort_unless` for HTTP conditions (403, 404, 409); the handler preserves the exception status.
2. Domain layer (Action, Payload, Support): `throw_if`/`throw_unless` with framework exceptions. `InvalidArgumentException` renders as 400, `ModelNotFoundException` as 404, and `ConflictHttpException` as 409 (see `bootstrap/app.php:110-121,137-157`). Do not use `abort*` in this layer.
3. Exception-to-ProblemResponse mapping only in the handler; controllers do not write manual error responses.
4. Error messages via translation keys `__()`, not hardcoded strings.
5. `findOrFail`, `firstOrFail`, and `valueOrFail` are Builder methods (`vendor/laravel/framework/src/Illuminate/Database/Eloquent/Builder.php:658,823,913`), callable from a model through magic forwarding. They throw `ModelNotFoundException` when no row matches. `updateOrFail` and `deleteOrFail` return `false` when `exists` is false (`Model.php:1217-1219,1863-1865`), while `saveOrFail` has no such guard and runs `save()` in a transaction (`Model.php:1516-1519`). None of the three model methods is a lookup.

## Forbidden

- No `abort`/`abort_if`/`abort_unless` in the domain layer (Actions, Payloads, Support)
- No try/catch in controllers to map errors (the handler handles it)
- No hardcoded error messages in throws
