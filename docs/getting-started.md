# Getting Started: Adopter Guide

Step-by-step guide for someone who forks or clones the kit to build an API product vertical. It covers install, the first module, dependencies, seeding, permissions, events, and private modules. It is not a reference: for conventions read [architecture.md](architecture.md) and [module-generator.md](module-generator.md).

## 1. Who this is for and the adoption model

This guide is for adopters, not for end users of an API. The adoption model is **copy once**: after a fork or clone the code belongs to the adopter, and the kit does not promise upstream upgrades that merge cleanly. That position is recorded in [ADR-0044](adr/0044-adopter-target-and-customization-points.md), which is still **Proposed**, so treat it as provisional until a real vertical proves the stable surface. Module boundaries and the public seams are decided in [ADR-0045](adr/0045-module-boundaries.md).

## 2. Install and first run

Requirements:

- PHP 8.4+ as constrained by `require.php` in `composer.json`; run `composer check-platform-reqs` to confirm the exact platform.
- Composer.
- The `intl` and `pdo` PHP extensions (`ext-intl`, `ext-pdo` in `composer.json`). The default `.env.example` uses SQLite, so `pdo_sqlite` must also be available.
- `composer check-platform-reqs` reports whether the current machine satisfies every package requirement.

Option A, the scripted path:

```bash
composer run setup
```

The script in `composer.json` runs `composer install`, copies `.env.example` to `.env` only when `.env` is missing, generates the app key, and runs `php artisan migrate --force`. It does **not** seed demo data. It was not executed here because it rewrites an existing `.env` and migrates the configured database; its steps were read from `composer.json`.

Option B, the manual path (same as the README):

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan serve
```

The migrate and seed steps were verified against a temporary SQLite database outside the repository: all migrations ran and the module seeders executed in dependency order (Media before IAM).

Demo data comes from `Modules\IAM\Database\Seeders\IAMSeeder`:

- `superadmin@example.com`, `admin@example.com`, `user@example.com`, and `unverified@example.com`, plus additional random users.
- The password is `DEFAULT_USER_PASSWORD` (`auth.default_password`). `.env.example` ships a development default; when the value is empty the seeder uses a random password. Override it in production.

Useful first checks:

```bash
php artisan route:list --path=api/v1   # module API routes
php artisan module:list               # activation status
composer ci:check                     # full quality gate
```

## 3. Your first module

```bash
php artisan module:make Blog --api
```

`--api` generates API scaffolding (routes plus controller); `--plain` generates a minimal skeleton; `--disabled` creates the module without enabling it. The generated structure and the layer commands are documented in [module-generator.md](module-generator.md).

Activation is explicit:

```bash
php artisan module:enable Blog
php artisan module:disable Blog
php artisan module:list
```

The status lives in `modules_statuses.json` (nwidart FileActivator). A module that is on disk but not enabled is not booted: its config, routes, and migrations are skipped. Routes belong in `modules/{Module}/routes/V1.php`, and route names follow `api.{version}.{module}.{name}` (for example `api.v1.iam.auth.login`). Module tests live in `modules/{Module}/tests` and run as part of the `Modules` test suite.

Controller convention: the built-in modules use single-action invokable controllers (`.ai/rules/controllers.md`). The `module:make` scaffold currently generates a multi-method resource controller (`index`, `store`, `show`, `update`, `destroy`) as a starting point.

The generated scaffold is not quality-gate clean in this checkout: PHPStan reports missing `SuccessResponse` generic types on the generated controller, Rector and Pint propose changes to the generated files, and the generated test contains a redundant expectation. Run `composer lint`, annotate the response generics, and rerun `composer ci:check` after you start editing the module.

## 4. Declaring dependencies

A module declares its dependencies in `module.json`:

```json
{
    "name": "IAM",
    "requires": ["Media"]
}
```

`requires` is a kit convention on top of nwidart, not an nwidart feature. Validate the graph with:

```bash
php artisan module:check-dependencies
```

The command checks every module on disk (including disabled ones): each dependency must be installed and enabled, and the graph must be acyclic. Cross-module references are allowed only into the public seams `Contracts`, `Models`, `Traits`, and `Rules`; everything else is internal to its module ([ADR-0045](adr/0045-module-boundaries.md)). Today IAM (core) requires Media (core).

## 5. Seeding

`database/seeders/DatabaseSeeder.php` discovers one seeder per enabled module:

- Preferred class: `Modules\{Module}\Database\Seeders\{Module}Seeder`.
- Fallback class: `Modules\{Module}\Database\Seeders\{Module}DatabaseSeeder` (what `module:make` generates, see [ADR-0020](adr/0020-single-iam-seeder.md)).

Enabled modules are ordered by their `requires` graph first and then by name, so a dependency seeds before its consumer. Disabled modules are ignored, and a `requires` entry that points to a disabled module is ignored for seeding. A cycle throws `LogicException`; with two scratch modules that require each other the message was `Circular module dependency: scratchblog -> scratchdep -> scratchblog`.

Use the root seeder:

```bash
php artisan db:seed
```

`module:seed {Module}` does not find the kit's `{Module}Seeder` classes, because nwidart looks for `{Module}DatabaseSeeder`:

```text
WARN Module [IAM] has no seeder: class [Modules\IAM\Database\Seeders\IAMDatabaseSeeder] not found.
WARN Module [Media] has no seeder: class [Modules\Media\Database\Seeders\MediaDatabaseSeeder] not found.
```

Generated modules do use the fallback name, so `module:seed {Module}` works for them while `php artisan db:seed` works for both.

## 6. Permissions and roles for a new module

Shared vocabulary lives in `app/` ([ADR-0007](adr/0007-iam-enums-in-app.md), [ADR-0045](adr/0045-module-boundaries.md)). Permissions are cases of `App\Enums\PermissionEnum` and roles are cases of `App\Enums\RoleEnum`.

`Modules\IAM\Database\Seeders\IAMSeeder` creates one permission row for every `PermissionEnum` case, gives the `admin` role every permission, and grants the `user` role only what the seeder explicitly grants (read the seeder for the current list). To add a permission:

1. Add a case to `PermissionEnum` (and a role to `RoleEnum` if needed).
2. Decide the grants in `IAMSeeder` and reseed with `php artisan db:seed`.
3. Protect the route with the `permission:{name}` middleware.
4. Bind the policy with `#[UsePolicy]` on the model ([ADR-0049](adr/0049-module-policies-use-policy-attribute.md)).

This flow was read from the enum, the seeder, and the route files; no scratch module was built for it.

## 7. Events

Modules do not use Laravel event auto-discovery. The generated `EventServiceProvider` sets `$shouldDiscoverEvents = true`, but that has no effect: `Illuminate\Foundation\Support\Providers\EventServiceProvider::shouldDiscoverEvents()` only returns true when the provider class is the framework's own base class. Register listeners explicitly.

Two explicit mechanisms were verified in a scratch module with `php artisan event:list`:

- `$listen` on the module `EventServiceProvider`.
- `Event::listen(...)` in the module provider's `boot()` method.

Both made the listener appear in `event:list`. Pick one and keep it consistent; do not rely on discovery.

## 8. Private modules

A private module is kept on disk, added to `.gitignore`, and left disabled in `modules_statuses.json` ([architecture.md](architecture.md), [README](../README.md)). Git ignores it, but the kit tools scan the filesystem. Verified with a disabled scratch module on disk:

| Tool | Behavior with a disabled, gitignored module |
|---|---|
| Pest | Its tests still run: the `Modules` suite globs `modules/*/tests` (`--list-tests` showed the file). |
| ArchitectureTest | Path-based tests scan it (an illegal cross-module import was reported). Namespace-wildcard `arch()` rules such as `Modules\*\Services` resolve to no files at all, because the autoloader registers per-module PSR-4 prefixes and no `Modules\` prefix, so they catch nothing in any module. |
| PHPStan | It is analyzed; errors inside it are reported. |
| Rector | Dry-run proposes changes inside it. |
| Pint | Its files are checked and reported. |
| `php artisan migrate` | Its migrations do **not** run while it is disabled; they ran after `module:enable`. Disabling a module does not roll back tables. |
| `php artisan route:list` | Its routes are not loaded while it is disabled. |
| Composer autoload | Its classes are still loadable (the merge plugin registers its PSR-4 prefixes). |
| `module:check-dependencies` | Its `requires` are still validated, and dependencies must be enabled. |

Warning: `.gitignore` only affects version control. A private module that is present locally is tested and analyzed locally even when CI (without the folder) never sees it. If it must not run, remove it from disk or adjust the tool paths; do not rely on the ignore entry. Its migrations and routes only apply when it is enabled.

## 9. Where to go next

- [architecture.md](architecture.md) - module anatomy and layer responsibilities.
- [module-generator.md](module-generator.md) - `module:make` and the layer commands.
- [coding-standards.md](coding-standards.md) - style, static analysis, and tooling.
- [testing.md](testing.md) - test layout, helpers, and running the suite.
- [rate-limiting.md](rate-limiting.md) and [api-standard.md](api-standard.md) - HTTP contract.
- [IAM module README](../modules/IAM/README.md) and [Media module README](../modules/Media/README.md) - the two core modules.
- [ADR index](adr/README.md) - why the conventions exist.

A deployment and operations guide is planned for a later phase ([issue #225](https://github.com/thomiOmi/laravel-starterkit-api/issues/225)); this page stops at local setup and module work.
