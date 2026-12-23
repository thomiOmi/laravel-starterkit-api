# Contributing to Laravel Starterkit API

Thanks for considering a contribution. This project is a starter kit, not a product: every change must keep the kit minimal, production-ready, and easy to fork.

## Development Environment

```bash
composer install
cp .env.example .env
php artisan key:generate
php artisan migrate --seed
```

For CI-like preparation without an existing database:

```bash
composer setup:ci
```

## Code Style and Static Analysis

- Run `vendor/bin/pint --format agent` after editing PHP files.
- Run `composer types:check` (PHPStan level max). Fix the root cause of every error; never add `@phpstan-ignore` and never edit `phpstan.neon` to silence checks.
- Run `composer test` before finishing: unit and feature tests must pass. Coverage runs locally via `composer test:coverage`; CI has no coverage, mutation, or type-coverage gates.
- Do not change `tests/Architecture/ArchitectureTest.php` unless explicitly approved. Architecture tests are the source of truth for conventions.

## Testing

- This project uses Pest 5. Feature tests are preferred over unit tests.
- Behavior changes must be programmatically tested. Add or update tests, then run the affected suite:

```bash
php artisan test --compact --filter=TestName
```

- Pure copy, styling, and layout-only changes do not require new or updated tests.

- Full quality gate before pushing:

```bash
composer ci:check
```

## Commit Conventions

This repository uses Conventional Commits:

- Types: `feat`, `fix`, `build`, `chore`, `ci`, `docs`, `perf`, `refactor`, `revert`, `style`, `test`.
- Optional scope matching the touched area, e.g. `feat(iam)`, `docs(adr)`, `chore(github)`.
- Keep the message lowercase and concise, describing the change, not the intent.

A pre-commit hook runs `composer lint:staged` automatically.

## Working on Modules

- Create a module with `php artisan module:make`; see `docs/module-generator.md`.
- Modules are self-contained under `modules/{Module}/` and activated via `php artisan module:enable` (status in `modules_statuses.json`). Do not register module routes, models, or migrations in the shared `app/` or `routes/` areas.
- The module boundary rules live in `mortise.json` and are checked by the Mortise preset (ADR-0052). A module may use another only as `allowed-use` permits, with no cycles, and cross-module references are allowed only into the public surface `Contracts`, `Traits`, `Concerns`, and `Rules`. Every other layer is internal. Media must not import IAM. Today IAM may use Media, and Media may use no other module.
- Read `.ai/rules/` before creating or editing module code; conventions are settled there.

## Documentation

- `docs/` is the canonical documentation: PRD for what/why, ADRs for settled decisions, `docs/*.md` for how-to.
- New settled decision: write an ADR from `docs/adr/template.md` and add it to the index.
- Core rules and their enforcement: [docs/rules.md](docs/rules.md).
- Work tracking lives on GitHub, not in the repository: open an issue when work spans multiple pull requests or needs a decision, and record settled decisions as ADRs in `docs/adr/`. A clear single change can go straight to a pull request without an issue.

## Pull Requests

- Branch from `main` and open a pull request back to `main`.
- PRs are squash-merged; keep the PR title in conventional-commit form because it becomes the commit title.
- The `tests` workflow must pass on both PHP 8.4 and 8.5 (rector, pint, phpstan, tests, profanity).
- Fill out the pull request template, including the type of change and checklist.
- Review feedback applies to the whole diff, not just the latest commit.

## Reporting Bugs and Requesting Features

- Use the issue templates: bug reports need version, reproduction steps, and environment; feature requests need the problem and proposed solution.
- Security issues must not be filed as public issues. See `SECURITY.md`.
