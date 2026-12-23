# Laravel Standard Coding Guidelines

## Tech Stack

| Layer | Tech |
| --- | --- |
| Framework | Laravel 13 + PHP 8.4 |
| Database | MySQL |
| Package manager | Composer 2.9+ |
| Auth | Laravel Sanctum (token-based) |
| Role/Permission | Spatie `laravel-permission` |
| Social Auth | Laravel Socialite |
| Feature Flags | Laravel Pennant |

## Project Status

This starterkit is pre-1.0 (alpha): breaking changes to public APIs, schema, config, and documented behavior are allowed without a deprecation period. Prefer the simplest correct contract over backward compatibility, but record every breaking change in the PR description.

## Project Philosophy

| Principle | Meaning |
|---|---|
| **Production-ready, not overengineered** | Every abstraction must solve a real problem. Do not build config files, middleware, or services for scenarios that do not exist yet. Prefer inline code with a default over a configurable flag that is never changed. |
| **Laravel-native first** | Use built-in Laravel features before introducing custom code or new dependencies. Convention over configuration is the default — only extract to config when the value changes between environments or is consumed by 3+ call sites. |
| **Module isolation** | The boundary rules live in `mortise.json` and are checked by the Mortise preset (ADR-0052). A module may use another only as `allowed-use` permits, with no cycles, and cross-module references are allowed only into the public surface `Contracts`, `Traits`, `Concerns`, and `Rules`. Every other layer is internal. Media must not import IAM. Today IAM may use Media, and Media may use no other module. |
| **Explicit over magic** | Route middleware, authorization, and validation should be visible in the route definition and Form Request, not hidden in service providers or auto-discovery. |
| **Maintainability over cleverness** | Favor flat structures, final readonly classes, and explicit type hints. Code is written once and read many times. |

## Documentation and Language

- Documents (docs, rules): pure ASCII, no emoji, no en/em dash, no arrows, use hyphens.
- Code and comment language: English.
- This project uses the lowercase `modules/` directory; it overrides package guidelines that mention `Modules/`.

## Code Comments

- A TODO or FIXME comment in committed code must reference an open GitHub issue: `// TODO(#123): short description`. A bare TODO or FIXME without an issue number is not allowed.
- Agents do not create issues. When work must be deferred, ask the owner for the issue number, or leave the marker out and report the deferred item in the pull request description.
- Write a plain comment (not a TODO) to explain an intentional limitation.

## API Convention

| Aspect | Detail |
| --- | --- |
| Base URL | `/api/v1/...` (lowercase) |
| Auth | `Authorization: Bearer {token}` (Sanctum) |
| Response | `SuccessResponse` / `ProblemResponse` — `{status, title?, detail?, data, meta?}` (NO `success` boolean) |
| Error | `ProblemResponse` — RFC 9457 |
| Date format | `Y-m-d H:i:s` |
| Route names | `api.{version}.{module}.{name}` |

## Project Rules (`.ai/rules/`)

Area-specific conventions (testing, controllers, actions, models, routes, responses, database) live in `.ai/rules/` and are matched to files by glob. Read the rule files matching your work before editing. When the user asks you to record a settled convention, use `record-rule` so the next agent inherits it.

- Only record a rule when the user explicitly asks for one; never record one on your own initiative, as a side effect of a change, or to summarize work you just did.
- Core rules and their enforcement: [docs/rules.md](../../docs/rules.md).

## Quality Gates

- Local order: `composer rector` -> `composer lint` -> `composer types:check` -> `composer test` -> `composer test:profanity` (Rector refactors first, Pint formats the result, then PHPStan and Pest validate)
- After writing PHP code: `composer rector` (apply refactors), then `composer lint` (all files) or `composer lint:staged` (pre-commit)
- Then: `composer types:check` (phpstan)
- Run tests: `composer test` (pest, unit + feature) and `composer test:profanity`
- Before pushing: `composer ci:check` (runs rector:dry -> lint:check -> types:check -> test -> test:profanity in order)
- Coverage runs locally via `composer test:coverage`; CI has no coverage, mutation, or type-coverage gates
- Fix all errors in code (do NOT modify `phpstan.neon`, `pint.json`, `rector.php`, or other dev tool configs without approval); do NOT use `@phpstan-ignore` — fix the root cause instead
- One documented exception: the Larch expectations in `tests/Architecture/` carry scoped `@phpstan-ignore method.notFound` because Larch registers them as Pest macros at runtime and the Pest PHPStan extension cannot see them. Remove the ignores when Larch ships PHPStan support. Do not copy the pattern elsewhere.
- Follow existing code conventions — check sibling files and `.ai/rules/` before creating new ones
- Behavior changes must have a corresponding test; pure copy, styling, and layout-only changes do not require new or updated tests.

## Architecture Test Rules (`tests/Architecture/`)

- **DO NOT** modify the files in `tests/Architecture/` unless explicitly instructed by the user
- If architecture tests fail due to code changes, **report the failure to the user** and let them decide how to proceed — do NOT auto-ignore the rule
- The architecture tests are the project's single source of truth for conventions; changes require deliberate human approval

## Agentic Development (Laravel Boost & Agent Skills)

- **Laravel Boost**: Accelerates development with framework-specific guidelines and MCP tools (`search-docs`, `database-schema`, etc.).
- **Agent Skills**: Uses the [agentskills.io](https://agentskills.io) format for domain-specific expertise.
- **Location**: Guidelines in `.ai/guidelines/`, Skills in `.ai/skills/`.
- **Activation**: Guidelines are loaded upfront; Skills are activated on-demand via triggers (`skill` tool).
- **Update**: Run `php artisan boost:update --discover` to sync/re-apply all guidelines and skills.

## File Ownership Rules

| File/Dir | Managed by | Edit via |
|---|---|---|
| `AGENTS.md` | Laravel Boost (auto-generated) | **DO NOT** edit directly — edit `.ai/guidelines/` or `.ai/skills/` instead |
| `.ai/guidelines/` | You (survives `boost:update`) | Edit directly — source files for AGENTS.md guidelines section |
| `.ai/rules/` | Boost `record-rule` + you | Record via `record-rule`; hand-edits allowed but keep `index.md` in sync |
| `.ai/skills/` | You (survives `boost:update`) | Edit directly — Boost-managed agent skills |
| `.agents/` | AI agent's skill/rules system | **DO NOT** edit directly — let the AI agent manage it |
