---
paths:
  - 'tests/**'
  - 'modules/*/tests/**'
  - 'tests/**/*.php'
  - 'modules/*/tests/**/*.php'
---

# Tests

## Goal

Structured Pest tests with typed helpers; module tests self-contained in `modules/*/tests/`, shared app tests in `tests/`, all filterable by group.

## Rules

1. Use `it()` (never bare `test()`); `describe()` blocks are optional for grouping related concerns; names describe behavior, not implementation

2. Groups: layer groups are bound in `tests/Pest.php` (`app`, `feature`, `unit`, `arch`); each module adds its own `module:{alias}` group from its `modules/{Module}/tests/Pest.php`, which the root file discovers by globbing `modules/*/tests/Pest.php`. Module Pest.php files contain only the group binding (no `extend`/`use`); build `in()` paths from `__DIR__` so they resolve regardless of the including file. Module tests also inherit `feature`/`unit` from the root bindings; root/app tests may tag `module:{alias}` per-test when exercising that module from the application layer. A new module must ship its `tests/Pest.php` - there is no central list to update. Use smoke/slow/integration tags sparingly. Filter with `vendor/bin/pest --group=app` (shared only), `--group=feature` (all feature tests), or `--group=module:media` (one module). A group selecting 0 tests is a registration failure, not a pass: verify any new or changed group with `vendor/bin/pest --list-groups` and a real run. Pest team-management `todo()` is not in use in this codebase; if introduced it must carry `issue:` linkage - bare `todo()` is forbidden, matching the TODO-comment rule. See https://pestphp.com/docs/grouping-tests
3. Use typed helpers from `tests/Helpers.php` (`assertSuccessResponse`, `assertProblemResponse`, `assertPaginatedResponse`, `loginAsUser`, `loginAsRole`, `responseData`, `artisanCommand`) instead of inline `getData()`/`artisan()`
4. Shared tests MAY import module classes directly (models, factories, seeders, contracts, enums) - ArchitectureTest allows `Tests` to use `Modules\*\*`. `tests/Helpers.php` stays as a convenience seam for shared helpers, not a hard boundary. Module tests stay self-contained in `modules/*/tests/` and may import their own module plus other modules' public API seam (models, contracts)
5. Behavior changes require tests; pure copy, styling, and layout-only changes do not. Suites are `Architecture`, `Unit`, `Feature`, and `Modules` (`phpunit.xml`); `test:profanity` is a separate script, not a suite. Coverage runs locally via `composer test:coverage`; CI has no coverage, mutation, or type-coverage gates. Local quality flow: `composer rector` -> `composer lint` -> `composer types:check` -> `composer test` -> `composer test:profanity`. `composer ci:check` uses the non-mutating equivalents in this order: `rector:dry` -> `lint:check` -> `types:check` -> `test` -> `test:profanity`
6. RefreshDatabase for feature tests; the global `beforeEach` configures null logging, restores default module paths, and clears the permission cache; seed roles and create users per test; reusable helpers go to `tests/Helpers.php` (3+ files), named datasets to `tests/Datasets/{Name}.php` (2+ uses)
7. ArchitectureTest (tests/Architecture/ArchitectureTest.php) is the single source of truth for conventions; assertion changes require human approval (report first, do not auto-fix)
8. Asserting a literal config value: always pass the default argument. `config('modules.modules.iam.active', false)` is inferred by larastan as `bool`, so `expect(...)->toBeTrue()` is fine. Omitting the default (`config('modules.modules.iam.active')`) lets larastan resolve the exact literal from `config/modules.php`, and phpstan flags `pest.expectation.redundant` ("assertion is redundant" on `Expectation<true>`). Also avoid asserting an already-known literal directly (`expect(true)->toBeTrue()` is redundant). Because rector loads `phpstan.neon` but ignores its extensions (larastan is not loaded), rector will happily rewrite `$this->assertTrue(...)` to `expect(...)` even when phpstan considers the result redundant - so write the chained `expect()` form with default args from the start. See https://getrector.com/documentation/config-configuration#content-phpstan-integration.
9. Writing style follows the `testing-best-practices` skill, applied inline here:
   - Create tests with `php artisan make:test --pest {Name}`; never include the suite directory in the name (`SomeFeatureTest`, not `Feature/SomeFeatureTest` - the latter doubles the path)
   - Feature tests before unit tests; factories over manual model creation; datasets to avoid duplication (inline when used once, named in `tests/Datasets/` when reused)
   - Specific assertions over `assertStatus`: `assertSuccessful()` not `assertStatus(200)`, `assertNotFound()` not `assertStatus(404)`, `assertForbidden()` not `assertStatus(403)`
   - Fakes over mocks; when mocking, import the helper (`use function Pest\Laravel\mock;`)
   - Run the minimum needed before finishing: `php artisan test --compact --filter=testName`
10. Every PHP file under `tests/` and `modules/*/tests/` ends with `Test.php`, because phpunit.xml only runs that suffix (guard: test files have the Test suffix). The explicit exceptions are `Pest.php`, `Helpers.php`, `Expectations.php`, `TestCase.php`, files under a `Datasets/` or `Support/` folder, files ending `Fake.php`, `Stub.php`, `Spy.php`, or `Seeder.php`, and `tests/Feature/Http/Middleware/RecordingArrayStore.php` plus `tests/Unit/Builders/TestQueryBuilder.php`. A support file renamed to the `Fake` convention can drop its exception.

## Forbidden

- No bare `test()` calls
- No modifying ArchitectureTest.php without explicit approval
- No `--coverage`/`--type-coverage`/`--mutate` gates in CI; coverage runs locally via `composer test:coverage`

## Example

```php
describe('register', function () {
    it('creates a user', function () {
        config()->set('iam.features.self-registration', true);
        \Modules\IAM\Models\Role::query()->firstOrCreate([
            'name' => \App\Enums\RoleEnum::User->value,
            'guard_name' => 'sanctum',
        ]);

        $response = $this->postJson('/api/v1/auth/register', [
            'name' => 'John Doe',
            'email' => 'john@example.com',
            'password' => 'password123',
            'password_confirmation' => 'password123',
        ]);

        assertSuccessResponse($response, 201);
    });
});
```

## Isolate nwidart module singletons in fixture tests
Any test overriding modules.* config (paths.modules or activators.file.statuses-file) MUST call forgetModuleSingletons() from tests/Helpers.php, which drops both RepositoryInterface and ActivatorInterface singletons. FileActivator memoizes the statuses-file path on first resolution, so forgetting only 'modules' lets writes land in the real modules_statuses.json. Prefer bindFixtureModulePaths($root) when the fixture uses the standard {root}/modules + {root}/statuses.json layout. After running module tooling tests, verify with: git diff --exit-code modules_statuses.json

## Modular Pest testing conventions (strict Unit/Feature split)
Unit = pure logic only: no DB traits (RefreshDatabase/DatabaseTransactions), no model persistence, no HTTP calls; reading config and container services is allowed. Enforced by ArchitectureTest across root tests/Unit and modules/*/tests/Unit. Database-backed behaviour belongs in the module's Feature suite, where tests/Pest.php applies RefreshDatabase automatically (never add it per-file there). Prefer describe()/it() with datasets (->with([...])) over duplicated assertions. Assert envelopes via assertSuccessResponse/assertProblemResponse helpers; 422 responses expose an errors member so ->assertJsonValidationErrors([...]) works. Mock third parties at facade/driver boundaries (Socialite::shouldReceive), never final action classes.

## Hold UploadedFile fakes in a variable before probing the file
UploadedFile::fake() temp files are deleted with the instance. Chaining ->getRealPath()/->getPathname() into a helper (finfo, getimagesize) probes a deleted path and returns null. Assign $file first, then pass $file->getPathname().
