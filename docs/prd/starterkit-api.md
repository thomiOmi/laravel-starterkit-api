# PRD: Laravel Starterkit API

- Status: Approved
- Version: 2.3.0
- Date: 2026-12-03
- Related ADRs: see [docs/adr/README.md](../adr/README.md)

## What This Is

A production-ready Laravel 13 starterkit API that is scalable, modular, maintainable, and deliberately not overengineered. It ships a modular IAM (Identity & Access Management) core with Sanctum token auth, Spatie roles/permissions, Socialite social login, Pennant feature flags, ULID primary keys, and a standardized API contract (SuccessResponse / ProblemResponse per RFC 9457).

## Core Value

A modular, maintainable Laravel API starterkit that gives new projects a production-grade, standardized foundation without overengineering — every abstraction must earn its place.

## Personas

| Persona | Needs |
|---------|-------|
| API consumer (frontend/mobile) | Stable versioned API, predictable envelope, documented conventions, per-device auth |
| Application owner (admin) | Manage users, roles, permissions |
| Kit adopter (developer) | Copy the kit and build a vertical product without fighting infrastructure concerns |

## In Scope (v1)

### Authentication (AUTH-01..08)

| ID | Requirement | Status |
|----|-------------|--------|
| AUTH-01 | User can register with email and password | Done (Phase 2 + idempotency, ADR-0018) |
| AUTH-02 | User can log in and receive a Sanctum bearer token | Done (Phase 2) |
| AUTH-03 | User can log out (revoke current token) | Done (Phase 2) |
| AUTH-04 | User can manage per-device tokens (list, name, revoke) | Done (Phase 2) |
| AUTH-05 | User receives verification email and can verify email address | Done (Phase 2) |
| AUTH-06 | User can request a password reset and reset via email link/token | Done (Phase 2) |
| AUTH-07 | User can change password with current password confirmation | Done (Phase 2) |
| AUTH-08 | User can delete their account | Done (Phase 2) |

### Social Auth (SOCL-01..03)

| ID | Requirement | Status |
|----|-------------|--------|
| SOCL-01 | User can sign up/log in with Google OAuth | Done (Phase 3) |
| SOCL-02 | User can sign up/log in with GitHub OAuth | Done (Phase 3) |
| SOCL-03 | User can link/unlink a social account to their own account | Done (Phase 3) |

### Profile (PROF-01..03)

| ID | Requirement | Status |
|----|-------------|--------|
| PROF-01 | User can view their own profile | Done (Phase 3) |
| PROF-02 | User can update profile (name, avatar) | Done (Phase 3 + Media, ADR-0015) |
| PROF-03 | User can change email with re-verification | Done (Phase 3) |

### IAM Admin (IAM-01..09)

| ID | Requirement | Status |
|----|-------------|--------|
| IAM-01..05 | Admin CRUD for users (list, view, create, update, delete) | Done (Phase 4) |
| IAM-06..07 | Admin manages roles and permissions (list, create, update, delete) | Done (Phase 4) |
| IAM-08..09 | Admin assigns roles/permissions to users and roles | Done (Phase 4) |

### Feature Flags (FLAG-01..02)

| ID | Requirement | Status |
|----|-------------|--------|
| FLAG-01 | Admin can create/update/delete feature flags | Deferred - out of scope for 1.0.0 (ADR-0022) |
| FLAG-02 | Authenticated user can query feature flag state | Deferred - out of scope for 1.0.0 (ADR-0022) |

Reason: build-time flags are code decisions in module config and runtime flags use Pennant (ADR-0022); the kit does not expose a flag-management or flag-query API.

### Tenancy (ORG-01..04) - v2 scope

| ID | Requirement | Status |
|----|-------------|--------|
| ORG-01 | Modules activate via a Fortify-style allow-list (`modules_statuses.json`), no env toggle; non-enabled modules are fully inert | Done (ADR-0024, ADR-0029) |
| ORG-02 | Multi-tenancy ships as the opt-in `Organization` module wrapping stancl/tenancy ^3.10, disabled by default | Removed (ADR-0042) |
| ORG-03 | Single-database tenancy: tenant data scoped by `tenant_id` columns; no per-tenant databases | Deferred (ADR-0042) |
| ORG-04 | Users stay global; organizations (tenants) and membership are Organization-module concerns | Deferred (ADR-0042) |

### API Infrastructure (API-01..05)

| ID | Requirement | Status |
|----|-------------|--------|
| API-01 | All routes are versioned under `/api/v1` | Done (shipped) |
| API-02 | Responses use SuccessResponse/ProblemResponse RFC 9457 contract | Done (shipped) |
| API-03 | Auth routes enforce rate limiting with rate limit headers | Done (shipped) |
| API-04 | Mutating endpoints support idempotency keys | Done, opt-in per route (ADR-0018) |
| API-05 | API is documented via OpenAPI | Deferred to 1.x (ADR-0048); the contract is documented in `docs/api-standard.md` and module READMEs |

### Quality (QLTY-01..02)

| ID | Requirement | Status |
|----|-------------|--------|
| QLTY-01 | PHPStan max level, zero errors | Done (shipped) |
| QLTY-02 | 100% type coverage | Done (shipped) |

## Deferred / Out of Scope (v1)

| Feature | Reason |
|---------|--------|
| JWT (tymon/jwt-auth) | Sanctum bearer tokens map to per-device revocation; JWT is stateless and cannot (ADR-0001) |
| UUID/integer primary keys | ULID-only; configurable ID strategy was dead code (ADR-0002) |
| Encryption of IP/user-agent | False security, breaks diagnostics (ADR-0003) |
| UserRepository / repositories | Eloquent ORM is the repository |
| Entity-level providers | Module-level ServiceProvider only |
| DTOs/Payloads for standard HTTP flows | Only for queue jobs, CLI, cross-module consistency |
| Health endpoint (OBS-01) | Deferred - see issue #227 (plan recorded, not executed) |
| Laravel Pulse (OBS-02) | Skipped — web dashboard not relevant for API-only kit |
| Accounting module | Domain-specific, cannot be generalized (ADR-0016) |
| Domain model for organizations | Deferred - the Organization module was removed and tenancy is deferred (ADR-0042) |
| Per-organization roles/scoping | Deferred - tenancy is deferred (ADR-0042); global users remain the identity model |

## Architecture Overview

- **Modules**: nWidart/laravel-modules; activation via `modules_statuses.json` (FileActivator, `module:enable`/`disable`, ADR-0024, ADR-0029). `IAM` (core) + `Media` (first feature module) ship enabled. The module boundary rules live in `mortise.json` and are checked by the Mortise preset (ADR-0052). A module may use another only as `allowed-use` permits, with no cycles, and cross-module references are allowed only into the public surface `Contracts`, `Traits`, `Concerns`, and `Rules`; every other layer is internal. Media must not import IAM. Today IAM may use Media, and Media may use no other module. Media also ships image processing (conversions, responsive variants, on-demand modifiers) as a first feature module beyond IAM.
- **Routing**: per-module `RouteServiceProvider` loads `routes/V1.php` with prefix `api/v1`; names `api.{version}.{module}.{name}` (ADR-0029).
- **Controllers**: plain `abstract readonly Controller` base; invokable `final readonly` controllers (ADR-0009).
- **Responses**: `SuccessResponse` / `ProblemResponse` (RFC 9457), no `success` boolean.
- **Testing**: Pest 5, `describe()`/`it()`, typed helpers in `tests/Helpers.php`, module groups `module:{name}` — see [docs/testing.md](../testing.md).
- **Quality gates**: `composer rector` -> `composer lint` -> `composer types:check` -> `composer test` (unit + feature + modules, then architecture) -> `composer test:profanity`; `composer ci:check` before push. Coverage runs locally via `composer test:coverage`; CI has no coverage, mutation, or type-coverage gates.

## Constraints

- **Tech stack**: Laravel 13 + PHP 8.4/8.5 + MySQL-compatible (MariaDB/MySQL) or PostgreSQL, with SQLite for local development/tests (no Redis requirement; cache/queue default to database)
- **Auth**: Laravel Sanctum bearer tokens (per-device session management) — settled decision (ADR-0001)
- **IDs**: ULID-only primary keys — settled decision (ADR-0002)
- **Language**: All datetime fields in API responses MUST use `Y-m-d H:i:s`
- **Testing**: Pest feature tests with RefreshDatabase; every change requires a test
- **No overengineering**: no config files, middleware, or services for scenarios that do not exist yet

## Metrics / Success Criteria

- Full test suite green serial + parallel, `composer ci:check` pass (coverage runs locally via `composer test:coverage`; CI has no coverage, mutation, or type-coverage gates)
- Architecture test suite is the single source of truth for conventions; changes require human approval
- New project can scaffold a module (`module:make`) and extend IAM patterns without fighting infrastructure

## Document Relations

- **Decisions**: [docs/adr/](../adr/README.md) — why each convention exists
- **Execution status**: tracked in GitHub issues - phase-by-phase work and open decisions live there, not in the repository
- **Technical details**: [docs/](../README.md) — api-standard, architecture, auth, testing, rbac, etc.

## Revision History

| Version | Date | Change |
|---------|------|--------|
| 1.0.0 | 2026-08-11 | Migrated from legacy planning docs into canonical `docs/`; corrected stale stack facts (no Redis); requirement statuses updated to actual shipped state |
| 2.0.0 | 2026-08-11 | Added v2 scope: module registry allow-list (ORG-01), opt-in `Organization` tenancy module (ORG-02..03, ADR-0023/0024), global users + membership model (ORG-04, ADR-0025); updated Architecture Overview |
| 2.1.0 | 2026-10-19 | Organization module removed and tenancy deferred (ORG-02..04, ADR-0042); statuses and module overview updated to match the shipped kit |
| 2.2.0 | 2026-10-23 | API-05 marked Done with ADR-0043 (Scramble OpenAPI, local environment only by default); removed the stale Architecture test suite count |
| 2.3.0 | 2026-12-03 | API-05 changed to Deferred to 1.x after Scramble removal (ADR-0048) |
