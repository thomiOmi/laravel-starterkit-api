# Testing Conventions

## Composer Scripts

| Command | Description |
|---|---|
| `composer setup` | Install dependencies and prepare the application |
| `composer setup:ci` | Prepare the application for CI (copy .env, key:generate, sqlite, migrate) |
| `composer dev` | Run all dev processes concurrently (server, queue, logs) |
| `composer rector` | Apply Rector refactors (`@php vendor/bin/rector`) |
| `composer lint` | Auto-fix code style (`@php vendor/bin/pint --parallel`) |
| `composer lint:staged` | Auto-fix code style for staged files only (`@php vendor/bin/pint --parallel --dirty`) |
| `composer lint:check` | Check code style without modifications |
| `composer types:check` | Run PHPStan static analysis (level max, includes test files via `pest-plugin-phpstan`) |
| `composer test` | Run the full test suite with `vendor/bin/pest --parallel` |
| `composer test:coverage` | Run the test suite with Xdebug coverage enabled |
| `composer test:profanity` | Run profanity checks on test files |
| `composer test:profile` | Run the suite and report the slowest tests (`vendor/bin/pest --profile`) |
| `composer ci:check` | Full CI pipeline - runs `rector:dry`, `lint:check`, `types:check`, `test`, then `test:profanity` |

### Tooling notes

- Test scripts run `vendor/bin/pest` directly (not `php artisan test`), so the process runs in a single PHP context, and `--configuration` can point at any XML file without Collision overriding it.
- `phpunit.xml` is strict: `failOnDeprecation`, `failOnNotice`, `failOnPhpunitDeprecation`, `failOnPhpunitNotice`, `failOnEmptyTestSuite`, `failOnWarning`, `failOnRisky`, and `beStrictAbout*` are all enabled. `database/` and `modules/*/Database` stay excluded from the coverage `<source>` (migration `down()` methods and unused seeders/factory states are not exercised by tests; revisit when module tests land).
- PHPStan output is wrapped by `laravel/pao` in a JSON envelope when an AI agent is detected. Set `PAO_DISABLE=1` to see raw output; use `phpstan clear-result-cache` (with `PAO_DISABLE=1`) to clear the result cache.

The recommended pre-push workflow:

```bash
composer rector          # apply Rector refactors
composer lint            # format the result
composer types:check     # static analysis
composer test            # unit + feature tests
composer test:profanity  # profanity checks
```

## Xdebug and Coverage

`composer test` runs with `XDEBUG_MODE=off`, so the suite is not slowed down by Xdebug.

- Step-by-step debugging: run `vendor/bin/pest` directly with Xdebug active (for example `vendor/bin/pest tests/Unit/SomeTest.php`).
- Local coverage: run `composer test:coverage`, which sets `XDEBUG_MODE=coverage` and passes `--coverage` to Pest.
- Coverage status: `composer test:coverage` currently exits 1 even though all tests pass, because tests whose `covers()` is narrower than the code they execute are reported as risky and `failOnRisky` is enabled; this is not a regression and the command is not part of `ci:check`. The risky coverage metadata is a known limitation that has not been fixed.
- CI does not enable a coverage driver; coverage is a local concern.

## Directory Structure

```text
tests/
├── .pest/                    # Pest snapshot storage (generated, do not edit)
├── Architecture/
│   └── ArchitectureTest.php  # arch() suite - source of truth for code conventions
├── Datasets/                 # Named datasets for ->with('name') used in 2+ tests
├── Feature/                  # HTTP feature tests (RefreshDatabase)
│   ├── Console/              # Artisan command tests
│   └── Http/                 # Middleware and form request tests
├── Unit/                     # Unit tests (no RefreshDatabase)
│   ├── Concerns/
│   ├── Enums/
│   ├── Http/                 # Middleware, responses, exceptions, requests
│   ├── Models/
│   ├── Notifications/
│   └── Support/
├── Expectations.php          # Pest expectation pipes (snapshot timestamp stripping)
├── Helpers.php               # Typed assertion helpers (assertSuccessResponse, etc.)
├── Pest.php                  # TestCase binding per directory + global beforeEach
└── TestCase.php              # Base test case (abstract)
phpunit.xml                   # Strict PHPUnit configuration and coverage source
```

Notes:

- `Pest.php` also registers module test paths: `modules/*/tests/{Feature,Unit}`. Module tests live inside each active module (for example, `modules/IAM/tests/` and `modules/Media/tests/`).
- `phpunit.xml` is strict (`failOnDeprecation`, `failOnNotice`, etc.) — see Tooling notes above.

## Expectations (`tests/Expectations.php`)

Custom expectation API extensions. Only `expect()->pipe()` customizations live here — custom `expect()->extend()` methods are **not** recognized by PHPStan (`pest-plugin-phpstan` only understands built-in matchers), so response-level assertions are typed functions in `tests/Helpers.php` instead.

| Expectation | Description |
|---|---|
| `toMatchSnapshot()` | (pipe) Strip dynamic `timestamp` before comparing against stored `.snap` file |

Pest re-binds the pipe closure to the expectation at runtime, so `$this` refers to `Pest\Expectation` inside it (documented with a `@var Expectation<mixed> $this` docblock). `pest-plugin-phpstan` only types `$this` for test closures, not pipe closures, so the `$this->value` accesses carry `@phpstan-ignore-next-line` — the same pattern Pest core itself uses in `src/Concerns/Pipeable.php`.

## Response assertion helpers (`tests/Helpers.php`)

Typed functions for asserting API response envelopes (PHPStan-safe, unlike custom expectations).

| Function | Parameters | Description |
|---|---|---|
| `assertSuccessResponse()` | `int $status = 200, ?string $title = null` | Assert JSON: `status`, `title`, `detail`, `data` — skips body check for 204/205 |
| `assertProblemResponse()` | `int $status = 422, ?string $type = null` | Assert `Content-Type: application/problem+json`, JSON structure: `type`, `title`, `status`, `detail`, `timestamp` |
| `assertPaginatedResponse()` | — | Assert JSON structure: `status`, `data`, `meta` with `per_page` and `has_more` |
| `assertHasTraceId()` | — | Assert `X-Trace-ID` header present and non-empty |
| `assertSunsetHeader()` | `string $date` | Assert `Sunset` header matches RFC 7231 format |

Each helper takes a `TestResponse` and returns it, so assertions can be chained:

```php
$response = $this->postJson('/api/v1/users', $payload);

assertSuccessResponse($response, 201);
assertProblemResponse($response, 422, 'validation-failed');
```

## Helpers (`tests/Helpers.php`)

Global helper functions for authentication and API responses.

| Function | Returns | Description |
|---|---|---|
| `loginAsUser(?User $user, array $abilities)` | `User` | Authenticate with Sanctum (verified user). Default abilities: `['*']` |
| `loginAsUnverifiedUser(?User $user, array $abilities)` | `User` | Authenticate with Sanctum (unverified user). Default abilities: `['*']` |
| `loginAsRole(RoleEnum $role, ?User $user, array $abilities)` | `User` | Authenticate a verified user and assign a role. Requires the role to exist (seed `IAMSeeder` in the test) |
| `loginAsSuperAdmin(?User $user, array $abilities)` | `User` | Authenticate a verified user with the `super-admin` role |
| `loginAsAdmin(?User $user, array $abilities)` | `User` | Authenticate a verified user with the `admin` role |
| `loginAsUserRole(?User $user, array $abilities)` | `User` | Authenticate a verified user with the basic `user` role |
| `responseData(Response $response)` | `array` | Decode JSON response content — use instead of `$response->getData(true)` (satisfies PHPStan) |
| `assertSuccessResponse()` | `TestResponse` | Assert the success envelope (see table above) |
| `assertProblemResponse()` | `TestResponse` | Assert the RFC 9457 problem details envelope (see table above) |
| `assertPaginatedResponse()` | `TestResponse` | Assert the paginated envelope (see table above) |
| `assertHasTraceId()` | `TestResponse` | Assert the `X-Trace-ID` header (see table above) |
| `assertSunsetHeader()` | `TestResponse` | Assert the `Sunset` header (see table above) |
| `artisanCommand(TestCase $test, string $command, array $parameters = [])` | `PendingCommand` | Run an artisan command from a feature test — use instead of `$this->artisan()` (resolves the `PendingCommand\|int` union) |

### File-level helpers

If a helper is only used in one test file, define it at the top of the file (outside any `describe`/`it`). Only extract to `tests/Helpers.php` when reused in 3+ test files.

```php
// At the top of the test file
function makeFilter(array $query = [], array $config = []): TestFilter
{
    return new TestFilter($query, $config);
}
```

## Global behavior coverage

Shared, app-wide behavior is covered in dedicated files so every global pipeline change is tested:

| File | Covers |
|---|---|
| `tests/Unit/Concerns/HasDefaultBehaviorTest.php` | Model default behavior: ULID keys, string key type, `Y-m-d H:i:s` date serialization |
| `tests/Unit/Http/Exceptions/ExceptionHandlerTest.php` | Exception handler render rules for validation, auth, forbidden, not found, rate limit, bad request, generic HTTP, and internal error - `smoke` group. The 409 conflict rule is covered by `tests/Feature/Http/Middleware/HandleIdempotentRequestsTest.php` |
| `tests/Feature/Http/Middleware/GlobalApiMiddlewareTest.php` | Global API pipeline: 404 problem responses, `X-Trace-ID`, security headers on error responses — `smoke` group |

Exception responses are decorated with `X-Trace-ID` and security headers via `$exceptions->respond(...)` in `bootstrap/app.php`, because middleware that sets headers after `$next()` never runs when a request throws.

## Datasets (`tests/Datasets/`)

Named datasets used via `->with('name')`. Created with `php artisan pest:dataset {Name}`.

| File | Contents | Used by |
|---|---|---|
| `FilterOperators.php` | Filter operators (`eq`, `neq`, `gt`, `gte`, `lt`, `lte`, `like`, `in`) | `BaseQueryBuilderTest` |
| `SecurityFailCases.php` | Failing security-related config cases (`APP_DEBUG`, `APP_ENV`, `APP_URL`, etc.) | `ProductionSecurityCheckTest` |

### Adding a new dataset

```bash
php artisan pest:dataset MyDataset
```

Edit the generated file in `tests/Datasets/MyDataset.php`. Use in tests:

```php
it('handles each case', function (string $input, string $expected) {
    // ...
})->with('myDataset');
```

Inline datasets are acceptable only when the dataset is used by a single `->with()` call.

## describe() / it() / group()

### describe()

`describe()` blocks are optional. Use them to group related concerns when it improves readability; nesting is allowed for sub-grouping.

```php
describe('PaginationRequest', function () {
    describe('per page', function () {
        it('accepts values between 1 and 100', function () { ... });
    });

    describe('page number', function () {
        it('defaults to 1', function () { ... });
    });
});
```

### it()

All test cases use `it()` — never bare `test()`. Name must describe expected behavior, not implementation.

✅ `it('returns 422 when email is missing')`  
✅ `it('caches locale for 3600 seconds')`  
❌ `it('testValidation')`  
❌ `test('email validation')`  

### group()

Use `->group()` for cross-cutting categorization. Useful for CI pipelines and targeted test runs.

```php
it('sends email via sendgrid', function () {
    // ...
})->group('integration', 'slow');

it('loads the landing page', function () {
    // ...
})->group('smoke');
```

Predefined groups:

| Group | Purpose |
|---|---|
| `'module:{alias}'` | All tests for one module (for example `'module:media'` or `'module:iam'`), bound in the module's own `tests/Pest.php` and discovered by the root test registry |
| `'smoke'` | Critical-path tests for deployment validation |
| `'slow'` | Tests that take >5 seconds |
| `'integration'` | Tests that hit external services |

Run with: `php artisan test --group=smoke` or `vendor/bin/pest --group=module:media`

A group that selects 0 tests means its binding is not registered - check `vendor/bin/pest --list-groups` before trusting an empty run. Add new groups sparingly. Prefer `--filter` for most filtering needs.

Pest team-management todos (`->todo()`, `->wip()`, `->done()`) are not currently used in this codebase. If introduced, `todo()` must link to a GitHub issue (`->todo(issue: 123)`); bare todos are treated like bare TODO comments and are not allowed.

## External service integration tests

A few tests hit real external services and skip unless an explicit flag is set. The default suite and `composer test` never require these services.

| Flag | Suite | Service |
|---|---|---|
| `MEDIA_S3_INTEGRATION=1` | `modules/Media/tests/Feature/Integration/Storage` | An S3-compatible endpoint (CI uses LocalStack) |
| `MEDIA_CLAMAV_INTEGRATION=1` | `modules/Media/tests/Feature/Integration/Scanners` | A ClamAV daemon on port 3310 |

The S3 suite reads the standard `AWS_*` settings from the environment and expects the configured bucket to already exist. A local LocalStack run uses the `lstk` CLI (or the LocalStack MCP) to start the emulator and create the bucket:

```bash
lstk start
lstk aws s3 mb s3://media
AWS_ENDPOINT=http://127.0.0.1:4566 \
AWS_ACCESS_KEY_ID=test AWS_SECRET_ACCESS_KEY=test \
AWS_DEFAULT_REGION=us-east-1 AWS_BUCKET=media \
AWS_USE_PATH_STYLE_ENDPOINT=true MEDIA_S3_INTEGRATION=1 \
vendor/bin/pest modules/Media/tests/Feature/Integration/Storage
```

The dedicated `s3` CI job starts a token-free RustFS S3-compatible service, waits for its health endpoint, creates the bucket with the AWS SDK, and runs the same directory. RustFS is used in CI because the current LocalStack image requires a `LOCALSTACK_AUTH_TOKEN` to start. The suite also passes against a throwaway RustFS container:

```bash
docker run -d --name rustfs-s3 -p 9000:9000 \
  -e RUSTFS_ACCESS_KEY=rustfsadmin -e RUSTFS_SECRET_KEY=rustfsadmin-secret \
  rustfs/rustfs:latest
```

Then export the same `AWS_*` values as the LocalStack example with `AWS_ENDPOINT=http://127.0.0.1:9000`, `AWS_ACCESS_KEY_ID=rustfsadmin`, and `AWS_SECRET_ACCESS_KEY=rustfsadmin-secret`, and create the bucket first. The `s3` Flysystem driver requires the optional `league/flysystem-aws-s3-v3` package. The kit installs it as a dev dependency so these tests and CI run against a locked version; production adopters install it themselves only when they configure an S3 disk.

## Snapshot Testing

Snapshots are stored in `tests/.pest/snapshots/**/*.snap`. The Expectation Pipe in `Expectations.php` strips dynamic `timestamp` fields before comparison so snapshots are stable.

```php
it('matches snapshot for basic response', function () {
    $response = (new SuccessResponse(data: ['id' => 1]))->toResponse(new Request);

    expect($response->getContent())->toMatchSnapshot();
});
```

### Updating snapshots

```bash
composer test:snapshot
```

Commit the updated `.snap` files — they are the baseline and must be tracked in git.

## Agent Probe (`--agent`)

`pestphp/pest-plugin-agent` runs a one-off verification snippet inside a full Pest test — `RefreshDatabase`, factories, Laravel fakes, and authentication all work exactly as in a feature test:

```bash
vendor/bin/pest --agent='$user = \Modules\IAM\Database\Factories\UserFactory::new()->create(); $this->actingAs($user)->getJson("/api/v1/me")->assertOk();'
```

Rules:

- Every class must be fully qualified (the generated test file contains no `use` imports)
- Directory-scoped `beforeEach()` hooks do not run for the snippet — inline required setup at the top
- Keep each snippet focused on one behavior; pass `--agent` multiple times for several probes
- A probe is a verification tool, not a substitute for your test suite — write a real test in `tests/Feature` when the behavior deserves a lasting regression guard

## TIA (`--tia`)

Test Impact Analysis (built-in Pest 5) re-runs only the tests affected by your changes and replays the rest from cache. It is opt-in and runs only when the flag is passed explicitly (it is not auto-enabled in `tests/Pest.php`):

```bash
composer test:tia         # explicit TIA run
php artisan test --tia    # explicit TIA run
php artisan test          # always a full run
```

- The first run records the dependency graph and requires a coverage driver: `XDEBUG_MODE=coverage vendor/bin/pest --tia` (about 2x slower than a normal run). The graph is stored in `~/.pest/tia/{project}`
- Subsequent runs replay cached results, so only affected tests execute and the rest return from the cache
- After a large refactor, re-record the graph with `vendor/bin/pest --tia --fresh`
- `ci:check` never uses TIA — CI always runs the full suite

## Optimizing Tests

- **Parallel**: `composer test` runs every suite with `--parallel` (one process per CPU core). Each parallel worker gets its own SQLite `:memory:` database, so database state stays isolated.
- **Do not rely on shared files between tests.** Database isolation is handled per worker, but the filesystem is genuinely shared. A test that writes into `tests/` must clean up in `afterEach`, and anything it leaves behind will be visible to the architecture scan. Under `--parallel`, a test that needs to write fixtures must use a per-worker root (see `dependencyCheckFixtureRoot()` in `tests/Helpers.php`, derived from `UNIQUE_TEST_TOKEN`, falling back to `TEST_TOKEN` or the process id) instead of one shared static path.
- **Compact printer**: `--compact` is not configured in `tests/Pest.php` or in the composer scripts, so it only applies when passed explicitly. It prints only failures and reduces I/O.
- **Profiling**: `composer test:profile` runs `vendor/bin/pest --profile` to list the slowest tests — use it before optimizing specific tests.

## Test Placement & Isolation

| Location | Contains |
|---|---|
| `tests/` | App-layer tests (middleware, filters, requests, responses, console commands) and shared suites (`Unit`, `Feature`, `Architecture`) |
| `modules/*/tests/` | Module-internal tests (actions, builders, models, support, requests). Registered as the `Modules` testsuite in `phpunit.xml` |

Rules:

- App-layer tests MAY import module classes directly (models, factories, seeders, contracts, enums), matching `docs/architecture.md`. `tests/Helpers.php` remains a convenience seam for shared auth helpers such as `loginAsUser()` and `loginAsRole()`; it is not a hard boundary.
- Module-internal tests must stay self-contained in their module; they may import their own module plus another module's public API seam (models and contracts).
- Test fixtures shared across files go in `tests/Helpers.php`; parameterized cases use Datasets (inline when used by a single file, named when reused).
