# Coding Standards

## PHP Requirements
- PHP 8.4+
- `declare(strict_types=1)` on every file
- Use constructor property promotion, `final readonly` classes, typed properties
- No `mixed` types; use specific type hints (the response envelope is the documented exception: `SuccessResponse` accepts `mixed` data)

## Naming
- Classes: `PascalCase` (e.g. `CreateUserAction`)
- Methods/variables: `camelCase` (e.g. `isRegistered`)
- Database tables: `snake_case` plural (e.g. `users`)
- Route names: `api.{version}.{module}.{name}` (e.g. `api.v1.iam.auth.register`, `api.v1.iam.user.index`)

## Architecture
- Controllers: `final readonly` invokable classes with `__invoke()` -- no business logic
- Actions: `final readonly` with `handle()` method -- single responsibility
- Models in `modules/{Module}/app/Models/`. Use `HasDefaultBehavior` (ULID and date format); add `SoftDeletes` on models that need it
- No repositories: Use Eloquent directly within actions
- Payloads: `final readonly` DTOs with a `fromRequest()` factory; `toArray()` is used for mass-assignment to models (IAM convention), so payloads that are not mass-assigned (for example `MediaUploadPayload`) do not need it

## API
- All responses: `SuccessResponse` or `ProblemResponse` (RFC 9457) -- `{status, title?, detail?, data, meta?}`
- All errors: `ProblemResponse` (RFC 9457) -- `{type, title, status, detail, timestamp, instance?}`
- Date format: `Y-m-d H:i:s`
- Locale via `Accept-Language` header (en, id)
- No `success` boolean in responses

## Attributes
Use PHP 8 attributes over class properties:
- `#[Fillable([...])]` on models for mass assignment
- `#[Hidden([...])]` on models for hidden fields
- `#[UseFactory(Factory::class)]` on models for factory binding

## Config Access
Use typed config helpers instead of `Config` facade:
- `config()->string('key')`
- `config()->integer('key')`
- `config()->boolean('key')`
- `config()->array('key')`

## Rate Limiting
Three tiers:
- `auth`: 5/min per email + 10/min per IP
- `authenticated`: 120/min
- `api`: 60/min

## Testing
- Pest 5 with `RefreshDatabase`
- The global `beforeEach` configures null logging, restores default module paths, and clears the permission cache. Seed roles and create users per test via `tests/Helpers.php`; `loginAsRole()` expects the role to exist.
- Feature tests for each CRUD + auth flow
- Unit tests for pure logic; feature tests cover action behavior through HTTP
- Response assertion helpers: `assertSuccessResponse(status)`, `assertProblemResponse(status)`, `assertPaginatedResponse()`
- Behavior changes require tests; pure copy, styling, and layout-only changes do not
## Code Quality

- Local order: `composer rector` -> `composer lint` -> `composer types:check` -> `composer test` -> `composer test:profanity` (Rector refactors first, Pint formats the result, then PHPStan and Pest validate)
- Format: `./vendor/bin/pint --dirty --format agent` (preset `laravel` + `declare_strict_types`, `strict_comparison`, `no_superfluous_elseif`, `no_useless_else`, `array_push`, `backtick_to_shell_exec`, `visibility_required`, `modernize_types_casting`; `config/database.php` excluded via `notPath`)
- Static analysis: `./vendor/bin/phpstan analyse --memory-limit=512M` (level max, test files included via `pest-plugin-phpstan`; no baseline; `@phpstan-ignore` is not allowed except the documented ones in `tests/Expectations.php`, see `docs/testing.md`)
- Rector: `composer rector` (`PestSetList::CODING_STYLE`, `withComposerBased(laravel: true, phpunit: true)`, PHP sets resolved from `composer.json`, `withImportNames(removeUnusedImports: true)`, `phpstan.neon` auto-loaded by Rector, prepared sets for deadCode/codeQuality/typeDeclarations/privatization/codingStyle, `SafeDeclareStrictTypesRector` for `declare(strict_types=1)`, Laravel sets incl. `LARAVEL_CODE_QUALITY`/`LARAVEL_COLLECTION`/`LARAVEL_IF_HELPERS`/`LARAVEL_TESTING`/`LARAVEL_TYPE_DECLARATIONS`, and `RemoveDumpDataDeadCodeRector` for `dd`/`dump`/`ray`), parallel with 4 processes; `composer ci:check` runs it as `rector:dry`; skips `CarbonToDateFacadeRector` (for `app/Concerns/FormatDate.php`), `tests/Architecture/ArchitectureTest.php`, and `config/database.php`
- Clear PHPStan cache with `phpstan clear-result-cache` (prefix `PAO_DISABLE=1` — the `laravel/pao` wrapper breaks non-analyse commands)
- No `dd()`, `dump()`, `console.log()` in committed code
- Production security gate: `php artisan security:check`

## PHP Platform

`require.php` and `config.platform.php` are a coupled pair and must change together.

- `require.php` is `">=8.4.1"`
- `config.platform.php` is `"8.4.1"`

`8.4.1` is the real floor imposed by the dependency tree: 24 locked packages require `>=8.4.1` (16 Symfony packages, PHPUnit, and others). Two consequences:

- Do not set it to the exact current patch. A patch-level pin makes Composer reject any package needing a later `8.4.x` or 8.5, even though CI runs 8.4 and 8.5.
- Do not set it to `"8.4"`. Composer normalises that to `8.4.0`, which fails those `>=8.4.1` requirements and breaks resolution.

## Dev Tooling Provenance

Some tools are invoked directly but are not listed in `require-dev`, because a declared direct dependency requires them with a hard constraint. Do not "fix" this by adding them, that only creates a second constraint to maintain.

- `phpstan/phpstan` - required by `larastan/larastan` and `rector/rector`. Larastan is a PHPStan extension and cannot exist without it.
- `pestphp/pest-plugin-arch` - required by `pestphp/pest` at `^5.0.0`. Used by `tests/Architecture/ArchitectureTest.php`.
- `pestphp/pest-plugin-mutate` - required by `pestphp/pest` at `^5.0.2`. Unused for now; mutation gates are suspended.

The Pest plugins deliberately sit at mixed minor versions. That is each plugin's own release cadence, not drift. `^5.0` is the correct constraint for all of them; pinning them to a common minor would be unsatisfiable.

## Dependency Audit

CI runs `composer audit --abandoned=report`, not a bare `composer audit`.

A bare `composer audit` exits 1 whenever the lock contains an abandoned package, even with zero security advisories. `symplify/rule-doc-generator-contracts` is abandoned upstream and is a hard requirement of `driftingly/rector-laravel` 2.7.3, the latest stable release, so it cannot be removed while that package is used. Upstream `main` already drops the contracts, but the fix is unreleased and needs `rector/rector` >=2.9.5. It is dev-only, present in `packages-dev` and absent from the production `packages` set.

`--abandoned=report` keeps the package visible in the job log while exiting 0. Do not switch to `--abandoned=ignore`; that would silence any future abandoned package with no trace.

