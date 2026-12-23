---
status: accepted
date: 2026-12-23
supersedes: [ADR-0045]
superseded_by: null
tags: [architecture]
---

# ADR-0052: Module boundaries follow mortise.json

## Context

ADR-0045 decided that a module may depend on another only when it declares the dependency in `module.json` `requires`, and that cross-module references are allowed into `Contracts`, `Models`, `Traits`, and `Rules`. The kit enforced that with hand-written tokenizer tests in `tests/Architecture/ArchitectureTest.php` and with `App\Support\Modules\ModuleDependencyCheck`, exposed as `php artisan module:check-dependencies`.

The architecture suite has moved to nwidart/larch and its Mortise preset, which reads the same rule file as Mortise, `mortise.json` at the project root. Keeping the old enforcement next to it means two sources of boundary truth that can disagree. The `requires` field also drove the seeder order, so removing it needs a replacement order.

Rejected alternatives:

- Keep `requires` and the manual tests next to the Mortise preset. Rejected because the two lists drift apart and the preset already implements the rules.
- Keep `Modules` as a cross-module public seam. Rejected because a model is data plus behavior, not an integration surface. The one real exception, IAM's `User` importing the Media model, is recorded in `larch-baseline.json` instead.

## Decision

Chosen option: module boundary rules live in `mortise.json` and nowhere else.

1. `mortise.json` declares `no-circular-use`, `public-surface-only` with the folders `Contracts`, `Traits`, `Concerns`, and `Rules`, and `allowed-use` per module. Today IAM may use Media, and Media may use no other module.
2. `module.json` declares no inter-module dependencies. The `requires` field, `ModuleDependencyCheck`, `module:check-dependencies`, and the `modules.core` config key are removed.
3. Module seeders run by the `priority` field of `module.json`, lowest first, then by module name.
4. `tests/Architecture/ArchitectureTest.php` enforces the file through `arch()->preset()->mortise()`, a guard that every detected module is listed in allowed-use, and a rule that `App` does not use module layers outside the public surface. The guard does not require a module to be active, so a private module that is off on purpose does not turn the suite red.
5. Known violations are accepted only through `larch-baseline.json`, entry by entry.

## Consequences

- Good: one file and one tool own the boundary rules. A new module is caught by the guard when it is missing from allowed-use.
- Good: the seeder order is a plain field on the manifest instead of a graph computed at runtime.
- Bad: the preset checks imports only. Runtime links such as facades, container keys, events, and dispatched jobs are not checked.
- Bad: a module that is off is not boundary-checked while it is off. Its code must still be listed in allowed-use, and enabling it is part of changing its boundary code.
- Bad: baseline entries accept a violation permanently until the baseline is regenerated. The IAM `User` to Media model import stays accepted until the model seam is redesigned.
- Bad: the `priority` order must be maintained by hand when a module starts depending on another.
