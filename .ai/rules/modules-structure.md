---
paths:
  - 'modules/**'
  - 'stubs/module-generator/**'
---

# Module Structure

## Goal

Modules mirror the stock Laravel `app/` skeleton (mirror principle): `modules/{Module}/app/` mirrors `app/`, with the container folders `Http/` (Controllers, Middleware, Requests, Resources) housing HTTP layers exactly like `app/Http`. Module-scoped concerns live inside the module; shared concerns live in `app/` (shared vocabulary). Modules are generated with `php artisan module:make {Name}` (nwidart) and carry per-module metadata (`module.json`, `composer.json`) plus lowercase `config/`, `database/`, `routes/`, `tests/` directories (deviation from nwidart defaults, which use TitleCase `Database/` etc. - this kit standardizes on the Laravel lowercase convention).

## Rules

1. Module root layout: `app/` (mirrors Laravel app), `config/`, `database/` (factories, migrations, seeders), `routes/` (V1.php), `tests/` (Feature, Unit), `module.json`, `composer.json`
2. Module provider `app/Providers/{Module}ServiceProvider.php` extends `Nwidart\Modules\Support\ModuleServiceProvider` (see providers rule); `app/Providers/RouteServiceProvider.php` loads `routes/` files (see routes rule)
3. Required on ACTIVE modules (source of truth: test `module scaffolds follow the kit folder structure`): `app/Providers`, `config`, `database/factories`, `database/migrations`, `database/seeders`, `routes`, `tests/Feature`, `tests/Unit`. A generated module may satisfy a required folder with only a `.gitkeep` (the generator sets `gitkeep => true`); the "at least one file" condition applies to optional folders only.
4. Optional folders (only created if they contain at least 1 file, empty folders forbidden): `app/Http` (Controllers, Middleware, Requests, Resources), `app/Console/Commands`, `app/Exceptions`, `app/Features` (Pennant class-based features), `app/Jobs`, `app/Mail`, `app/Rules`, `app/Events`, `app/Listeners`, `lang/{locale}/`, `app/Models` (with `app/Models/Scopes` inside it - global scopes live in `app/Models/Scopes`), `app/Observers`, `app/Policies`, `app/Notifications`, `app/Actions`, `app/Builders`, `app/Services`, `app/Payloads`, `app/Support`, `app/Contracts`, `app/Enums`, `app/Concerns` (public seam for shared traits, may be imported by other modules per ADR-0045), `app/Traits` (legacy public seam, still allowed while modules migrate to `app/Concerns`), `docs/` (module operational documentation, e.g. Media). The module config file is `config/config.php`; database subfolders are `database/factories`, `database/migrations`, `database/seeders`.
5. Kit-specific layers without a skeleton counterpart: `app/Actions`, `app/Services`, `app/Payloads`, `app/Builders`, `app/MediaCollections`, `app/Features`, `config`, `database`, `routes`, `tests`, `lang`
6. `app/Http/Responses` is a global contract and is not mirrored into modules
7. Module alias is the lowercase module name (`iam`), not the TitleCase folder name; used for config keys, `config/config.php`, and the route name prefix (`api.v1.iam.`)

On-demand layers (Jobs, Events, Listeners, Mail, Rules, Exceptions, Lang, Observers, Scopes):

1. Created only if they contain at least 1 file (empty folders forbidden)
2. `lang/` at the module root is loaded by the nwidart base `ModuleServiceProvider` while the module is active
3. Detailed rules just follow Laravel conventions; no separate rule file per folder
4. The kit ships no listener directories and adds no `withEvents` discovery paths in `bootstrap/app.php`; module `EventServiceProvider` overrides keep the framework email verification listener. Register a listener explicitly only when a module actually needs one.

## Forbidden

- No empty folders as placeholders
- No hand-rolled module bootstrapping (no custom auto-discovery providers, no `config/modules.php` registry wiring) - nwidart handles activation via `modules_statuses.json` (FileActivator)

## Module Generator (`stubs/module-generator/`)

1. `php artisan module:make {Name}` scaffolds a backend-only module: `module.json`, `composer.json`, `config/config.php`, `routes/V1.php`, `app/Providers/{Module}ServiceProvider.php` + `EventServiceProvider.php` + `RouteServiceProvider.php`, `app/Http/Controllers/{Module}Controller.php`, `database/seeders/{Module}DatabaseSeeder.php`, `tests/`
2. Options: `--api` (generates API routes/controller), `--disabled` (module.json disabled), `--plain` (no scaffolding)
3. Stubs must stay in sync with the module conventions: final readonly single-action controllers (`__invoke`) returning `SuccessResponse`, `declare(strict_types=1)` in every PHP stub, attribute-based models (`#[Fillable]`, `#[Hidden]`, `#[UseFactory]`) and commands (`#[Signature]`, `#[Description]`), `file_exists` guards in RouteServiceProvider, route name `api.{version}.{module}.` prefix (see console-commands rule)
4. New kit layers require a matching stub so the generator produces convention-compliant files. Frontend scaffolding is intentionally off: the frontend entries in `config/modules.php` are commented out and their kit stubs were removed; enabling them uses nwidart's built-in stubs and requires restoring the matching `stubs.replacements` keys
5. Generator path mapping (config/modules.php `paths.generator`): interfaces -> `app/Contracts` (namespace `Contracts`), emails -> `app/Mail` (namespace `Mail`), resource -> `app/Http/Resources` (namespace `Http/Resources`), command -> `app/Console/Commands` (namespace `Console/Commands`), lang -> `lang`, helpers -> `app/Support` (namespace `Support`); scopes generate into `app/Models/Scopes` (nwidart derives the namespace from the model path - do NOT move the path). Casts, channels, classes, traits, component-class, and replacement stay at the vendor default (outside the anatomy)

## Declare inter-module dependencies in module.json requires
module.json carries an optional "requires" array listing dependency module names (TitleCase folder names, e.g. {"requires": ["Media"]}). Validate with `php artisan module:check-dependencies` (app/Console/Commands/ModuleDependencyCheckCommand.php): it fails when a dependency is not an installed/enabled module or when the graph has a cycle. IAM (core) requires Media (core). The architecture test allows core-to-core dependencies because both are listed in `config/modules.php` `core`. New modules get an empty "requires": [] scaffolded by the generator stub (stubs/module-generator/json.stub). Do not add requires for a module that is not registered in the config/modules.php allow-list.

Enforcement lives in `tests/Architecture/ArchitectureTest.php`: `modules only reference other modules through public layers` (allow-list `Contracts`, `Models`, `Traits`, `Rules`) and `module dependencies are declared in module.json`. Read those tests as the source of truth; this rule only explains the intent.
