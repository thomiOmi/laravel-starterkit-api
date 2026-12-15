---
status: accepted
date: 2026-12-12
supersedes: []
superseded_by: null
tags: []
---

# ADR-0050: Single-Action Controllers
## Context

Module controllers followed two shapes. IAM and Media use single-action (invokable) controllers, while the module generator scaffolded a resource controller with `index`, `store`, `show`, `update` and `destroy`. The generator also shipped `controller.stub` and `controller-api.stub` as byte-identical files, so `--api` had no real effect on the controller, and the route stub used `Route::apiResource`, which only fits a resource controller. This record replaces the scaffold description in ADR-0029; the rest of ADR-0029 still applies.

## Decision

Controllers are `final readonly` single-action classes with an `__invoke` method. The generator stubs follow that shape: the default stub is a minimal invokable action, the `--api` stub receives the `Request`, and the route stub registers one route for the controller instead of an API resource. Existing modules already follow this convention and are not migrated.

## Consequences

- New modules start with the same controller shape the built-in modules use.
- A controller that needs several endpoints is split into several controllers, one per action.
- The `--api` and `--invokable` stubs produce the same single-action shape; only the default stub is smaller (no `Request`).
- The route stub no longer covers resource CRUD; adopters add the routes they need.
- This record is a living document and can be revised when the convention changes.
