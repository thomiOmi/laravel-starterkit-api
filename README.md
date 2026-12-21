# Laravel Starterkit API

Opinionated Laravel 13 starter kit for building scalable APIs. Modular architecture with single-action controllers, action classes, and strict typing.

[![tests](https://img.shields.io/github/actions/workflow/status/thomiOmi/laravel-starterkit-api/tests.yml?branch=main&label=tests&style=flat-square)](https://github.com/thomiOmi/laravel-starterkit-api/actions/workflows/tests.yml)
[![PHP](https://img.shields.io/badge/PHP-8.4-8892BF?style=flat-square)](composer.json)
[![license](https://img.shields.io/github/license/thomiOmi/laravel-starterkit-api?style=flat-square)](LICENSE)

> **Project status: pre-1.0 (alpha).** Public APIs, database schema, configuration, and documented behavior may change without a deprecation period. Pin a commit or tag if you depend on stability. This note is removed when 1.0 is released.

## Features

- Modular architecture: self-contained modules under `modules/{Module}/` with their own routes, controllers, actions, payloads, models, and tests
- API versioning (`V1/`; V2 is deferred), RFC 9457 problem responses, uniform `SuccessResponse` / `ProblemResponse` envelopes
- Sanctum bearer-token auth, email verification, password reset, social auth (Google, GitHub)
- Role-based access control via Spatie `laravel-permission`
- Feature flags via Laravel Pennant
- ULID primary keys, idempotency middleware, sunset/deprecation headers, trace IDs
- Strict typing, single-action controllers, action classes, full quality gate via `composer ci:check`

## Technical Stack

| Layer | Technology |
|-------|-----------|
| Framework | Laravel 13 + PHP 8.4 |
| Auth | Sanctum (Bearer tokens) |
| RBAC | Spatie laravel-permission |
| Social Auth | Laravel Socialite (Google, GitHub) |
| Feature Flags | Laravel Pennant |
| Testing | Pest 5 |
| API Docs | Contract docs (`docs/api-standard.md`); generated OpenAPI is planned for 1.x (ADR-0048) |
| Static Analysis | PHPStan level max |
| Code Style | Laravel Pint |

## Prerequisites

- PHP 8.4 or 8.5 with the `intl` and `pdo` extensions, matching `require` in [composer.json](composer.json)
- Composer
- `pdo_sqlite` when you keep the default SQLite database from `.env.example`
- Run `composer check-platform-reqs` to confirm that your machine satisfies every requirement

The adopter walkthrough in [docs/getting-started.md](docs/getting-started.md) covers install in more detail.

## Quick Start

```bash
composer run setup
```

Or manually:

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
php artisan dev
```

For the full walkthrough - first module, dependencies, seeding, permissions, events, and private modules - see [docs/getting-started.md](docs/getting-started.md).

## Modules

| Module | Description | Docs |
|--------|-------------|------|
| IAM | Authentication, RBAC, social auth, feature flags | [README.md](modules/IAM/README.md) |
| Media | File uploads, image variants, signed URLs | [README.md](modules/Media/README.md) |

Modules are booted by `nwidart/laravel-modules` (see [ADR-0029](docs/adr/0029-nwidart-laravel-modules.md)): live activation status lives in `modules_statuses.json` (e.g. `{"IAM": true}`), and a module only loads when its entry is `true` -- a directory under `modules/` that is not enabled is silently ignored (config, migrations, and routes are skipped). This also enables private modules: keep the directory on disk and in `.gitignore` without enabling it for customers. Create new modules with `php artisan module:make` (see [module-generator.md](docs/module-generator.md)).

## Architecture

```
Request -> Middleware -> Controller (__invoke) -> Action -> Eloquent -> Response
```

- **Controllers** are `final readonly` invokable classes -- no business logic.
- **Actions** encapsulate single business operations with a `handle()` method.
- **Modules** are self-contained in `modules/{Module}/` with their own routes, controllers, actions, payloads, models, and tests.

## Structure

```
modules/
├── {Module}/
│   ├── app/               # Mirrors the Laravel app/ skeleton
│   │   ├── Actions/       # Single-purpose use cases
│   │   ├── Builders/      # Query string filtering (extends BaseQueryBuilder)
│   │   ├── Http/
│   │   │   ├── Controllers/   # V1/ for API versioning (V2 deferred)
│   │   │   ├── Requests/      # Form request validation
│   │   │   └── Resources/     # API resources
│   │   ├── Models/
│   │   ├── Payloads/      # Immutable DTOs with constructor promotion
│   │   ├── Providers/     # Service providers
│   │   └── ...            # Other module-specific directories (e.g., Services, Support)
│   ├── config/            # config.php merged into config('{alias}.*')
│   ├── database/
│   │   ├── factories/
│   │   ├── migrations/
│   │   └── seeders/
│   ├── routes/            # V1.php (V2 deferred)
│   ├── tests/             # Feature and unit tests
│   ├── composer.json      # Per-module package metadata (nwidart)
│   └── module.json        # nwidart module manifest
└── ...
app/                     # Shared application code
├── Concerns/            # Traits (FormatDate, HasDefaultBehavior, etc.)
├── Contracts/           # Interfaces (Identity)
├── Http/
│   ├── Middleware/      # AddDeprecationHeaders, AddTraceId, SetLocale, EnsureFeatureIsActive, AddSecurityHeaders
│   └── Responses/       # SuccessResponse, ProblemResponse (RFC 9457)
├── Providers/           # AppServiceProvider
└── Notifications/       # Shared notifications (VerifyEmail, ResetPassword)
config/
database/
├── factories/           # Shared factories
├── migrations/          # Shared migrations
└── seeders/             # Shared seeders
routes/
└── console.php
tests/                   # Shared tests / global test helpers
├── Architecture/        # Architecture tests (module isolation, layering, conventions, etc.)
├── Feature/             # Infrastructure tests (middleware, responses, etc.)
└── Unit/
```

## Documentation

| Document | Purpose |
|----------|---------|
| [docs/](docs/README.md) | Document map and index |
| [docs/getting-started.md](docs/getting-started.md) | Adopter guide: install, first module, dependencies, seeding, permissions, events, private modules |
| [docs/deployment.md](docs/deployment.md) | Single-server deployment guide: environment, nginx, proxies, caching, queue worker, scheduler, media, health checks |
| [docs/prd/](docs/prd/README.md) | Product requirements (PRD, v1 scope) |
| [docs/adr/](docs/adr/README.md) | Architecture Decision Records (Nygard format) |
| [docs/api-standard.md](docs/api-standard.md) | API response contract and envelope shapes |
| [docs/architecture.md](docs/architecture.md) | Module structure and architecture patterns |
| [docs/coding-standards.md](docs/coding-standards.md) | Code style and language conventions |
| [docs/module-generator.md](docs/module-generator.md) | `module:make` usage and module scaffolding |
| [docs/rate-limiting.md](docs/rate-limiting.md) | Throttle configuration (global tiers; auth details in `modules/IAM/README.md`) |
| [docs/rules.md](docs/rules.md) | Core rules mapped to the tests and tools that enforce them |
| [docs/testing.md](docs/testing.md) | Testing conventions: helpers, datasets, describe/it/group, TIA, probes |
| [modules/IAM/README.md](modules/IAM/README.md) | IAM: authentication, RBAC, social login, devices |
| [modules/Media/README.md](modules/Media/README.md) | Media: uploads, image variants, signed URLs |

## Testing

```bash
# Run all dev processes concurrently (server, queue, logs)
composer dev

# Full suite (unit + feature tests)
composer test

# Quality gate (rector + lint + static analysis + tests + profanity)
composer ci:check

# Profanity check
composer test:profanity
```

## Code Quality

```bash
# Auto-fix staged files (pre-commit)
composer lint:staged

# Auto-fix all files
composer lint

# Static analysis
composer types:check

# Full CI pipeline
composer ci:check
```

## Project Setup

```bash
# Install dependencies and prepare the application
composer setup

# Prepare for CI (no composer install, uses SQLite)
composer setup:ci
```

## Contributing

See [CONTRIBUTING.md](CONTRIBUTING.md) for development setup, commit conventions, and quality gates. Security issues: see [SECURITY.md](SECURITY.md) and report privately via GitHub Private Vulnerability Reporting.

## License

The Laravel Starterkit API is open-sourced under the [MIT license](LICENSE). The Laravel framework itself is open-sourced under the MIT license.
