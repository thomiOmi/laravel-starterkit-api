# Getting Started: Adopter Guide

Step-by-step guide for someone who forks or clones the kit to build an API product vertical. It covers install, the first module, dependencies, seeding, permissions, events, and private modules. It is not a reference: for conventions read [architecture.md](architecture.md) and [module-generator.md](module-generator.md).

## 1. Who this is for and the adoption model

This guide is for adopters, not for end users of an API. The adoption model is **copy once**: after a fork or clone the code belongs to the adopter, and the kit does not promise upstream upgrades that merge cleanly. That position is recorded in [ADR-0044](adr/0044-adopter-target-and-customization-points.md), which is still **Proposed**, so treat it as provisional until a real vertical proves the stable surface. Module boundaries and the public surface are decided in [ADR-0052](adr/0052-module-boundaries-follow-mortisejson.md).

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

The script in `composer.json` runs `composer install`, copies `.env.example` to `.env` only when `.env` is missing, generates the app key, and runs `php artisan migrate --force`. It does **not** seed demo data.

Option B, the manual path (same as the README):

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan dev
```

`php artisan migrate --seed` runs every migration and then the enabled module seeders in dependency order (Media before IAM). `php artisan dev` starts the web server, queue worker, and log tailing together, so queued media conversions are processed during local development.

Demo data comes from `Modules\IAM\Database\Seeders\IAMSeeder`:

- `superadmin@example.com`, `admin@example.com`, `user@example.com`, and `unverified@example.com`, plus additional random users.
- When seeding from a terminal, you choose the password for the demo accounts; without a terminal they use the factory default. In production the seeder asks for a super-admin instead and creates no demo accounts.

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

Controller convention: controllers are single-action invokable classes (`.ai/rules/controllers.md`), and the `module:make` scaffold generates the same shape.

## 4. Module boundaries

Modules do not declare dependencies in `module.json`. The boundary rules live in `mortise.json` at the project root and are checked by the Mortise preset in `tests/Architecture/ArchitectureTest.php`:

```json
{
    "rules": {
        "allowed-use": {
            "modules": {
                "IAM": ["Media"],
                "Media": []
            }
        }
    }
}
```

Cross-module references are allowed only into the public surface `Contracts`, `Traits`, `Concerns`, and `Rules`; everything else is internal to its module ([ADR-0052](adr/0052-module-boundaries-follow-mortisejson.md)). Today IAM uses Media, and Media uses no other module. The one accepted exception, IAM's `User` model using the Media model, is recorded in `larch-baseline.json`.

## 5. Seeding

`database/seeders/DatabaseSeeder.php` discovers one seeder per enabled module:

- Preferred class: `Modules\{Module}\Database\Seeders\{Module}Seeder`.
- Fallback class: `Modules\{Module}\Database\Seeders\{Module}DatabaseSeeder` (what `module:make` generates, see [ADR-0020](adr/0020-single-iam-seeder.md)).

Enabled modules are seeded by the `priority` field of `module.json`, lowest first, then by module name. A module that others build on gets the lower value. Disabled modules are skipped.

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

Shared vocabulary lives in `app/` ([ADR-0007](adr/0007-iam-enums-in-app.md), [ADR-0052](adr/0052-module-boundaries-follow-mortisejson.md)). Permissions are cases of `App\Enums\PermissionEnum` and roles are cases of `App\Enums\RoleEnum`.

`Modules\IAM\Database\Seeders\IAMSeeder` creates one permission row for every `PermissionEnum` case, gives the `admin` role every permission, and grants the `user` role only what the seeder explicitly grants (read the seeder for the current list). To add a permission:

1. Add a case to `PermissionEnum` (and a role to `RoleEnum` if needed).
2. Decide the grants in `IAMSeeder` and reseed with `php artisan db:seed`.
3. Protect the route with the `permission:{name}` middleware.
4. Bind the policy with `#[UsePolicy]` on the model ([ADR-0049](adr/0049-module-policies-use-policy-attribute.md)).

## 7. Events

Modules do not use Laravel event auto-discovery. The generated `EventServiceProvider` sets `$shouldDiscoverEvents = true`, but that has no effect: `Illuminate\Foundation\Support\Providers\EventServiceProvider::shouldDiscoverEvents()` only returns true when the provider class is the framework's own base class. Register listeners explicitly.

Two explicit mechanisms work:

- `$listen` on the module `EventServiceProvider`.
- `Event::listen(...)` in the module provider's `boot()` method.

Both register the listener, visible in `event:list`. Pick one and keep it consistent; do not rely on discovery.

## 8. Private modules

A private module is kept on disk, added to `.gitignore`, and left disabled in `modules_statuses.json` ([architecture.md](architecture.md), [README](../README.md)). Git ignores it, but the kit tools scan the filesystem. Behavior with a disabled module on disk:

| Tool | Behavior with a disabled, gitignored module |
|---|---|
| Pest | Its tests still run: the `Modules` suite globs `modules/*/tests`. |
| ArchitectureTest | Path-based rules scan it. The Mortise boundary check skips it while it is off, and it must still be listed in `mortise.json` allowed-use. |
| PHPStan | It is analyzed; errors inside it are reported. |
| Rector | Dry-run proposes changes inside it. |
| Pint | Its files are checked and reported. |
| `php artisan migrate` | Its migrations do **not** run while it is disabled; enabling the module runs them. Disabling a module does not roll back tables. |
| `php artisan route:list` | Its routes are not loaded while it is disabled. |
| Composer autoload | Its classes are still loadable (the merge plugin registers its PSR-4 prefixes). |

Warning: `.gitignore` only affects version control. A private module that is present locally is tested and analyzed locally even when CI (without the folder) never sees it. If it must not run, remove it from disk or adjust the tool paths; do not rely on the ignore entry. Its migrations and routes only apply when it is enabled. While it is disabled the Mortise preset does not check its imports, so enable it locally when you change its boundary code.

## 9. Where to go next

- [architecture.md](architecture.md) - module anatomy and layer responsibilities.
- [module-generator.md](module-generator.md) - `module:make` and the layer commands.
- [coding-standards.md](coding-standards.md) - style, static analysis, and tooling.
- [testing.md](testing.md) - test layout, helpers, and running the suite.
- [rate-limiting.md](rate-limiting.md) and [api-standard.md](api-standard.md) - HTTP contract.
- [IAM module README](../modules/IAM/README.md) and [Media module README](../modules/Media/README.md) - the two core modules.
- [ADR index](adr/README.md) - why the conventions exist.

For a production deployment on a single server, see [deployment.md](deployment.md); this page stops at local setup and module work.
