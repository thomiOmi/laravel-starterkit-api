---
status: accepted
date: 2026-12-08
supersedes: [ADR-0006]
superseded_by: null
tags: [architecture]
---

# ADR-0049: Module Policies Bound with #[UsePolicy]

- Supersedes ADR-0006
## Context

ADR-0006 decided that policies for module models live in the owning module (`Modules/{Module}/Policies`) and are registered explicitly with `Gate::policy()` from a `configurePolicies()` method in the module service provider.

The code no longer does that. Every module policy is attached to its model with the `#[UsePolicy]` attribute, and no provider under `modules/` or `app/` calls `Gate::policy()` or defines `configurePolicies()`. The policies are `UserPolicy` on `User`, `RolePolicy` on `Role`, `PermissionPolicy` on `Permission`, and `MediaPolicy` on `Media`; all four are bound with the attribute and none is left unbound.

## Decision

Keep each policy in the owning module under `app/Policies/`, and bind it with `#[UsePolicy(Policy::class)]` on the model it authorizes. Do not register module policies manually in service providers. This supersedes the registration mechanism of ADR-0006.

## Consequences

- The binding sits next to the model, so there is one source of truth and no hidden registration in providers.
- Module isolation is unchanged: policies stay inside the module that owns the model.
- Form Requests keep authorizing through `$user->can(...)` with model class names taken from config, so they do not import `Modules\*\Models`.
- ADR-0006's placement decision (policies live in the owning module) remains; only the registration mechanism changes.
