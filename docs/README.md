# Documentation

Canonical documentation for the Laravel Starterkit API. This directory is the source of truth for product requirements, decisions, and technical documentation.

## Document Map

| Path | Purpose |
|------|---------|
| [prd/](prd/README.md) | Product requirements: [starterkit-api.md](prd/starterkit-api.md) (main PRD, v1 scope) |
| [adr/](adr/README.md) | Architecture Decision Records with rationale (Nygard format) |
| [api-standard.md](api-standard.md) | API response contract and envelope shapes |
| [architecture.md](architecture.md) | Module structure and architecture patterns |
| [getting-started.md](getting-started.md) | Adopter guide: install and first run, first module, dependencies, seeding, permissions, events, private modules |
| [deployment.md](deployment.md) | Single-server deployment guide: prerequisites, environment, nginx, proxies, caching, queue worker, scheduler, media, health checks, security gate |
| [coding-standards.md](coding-standards.md) | Code style and language conventions |
| [../modules/Media/docs/operations.md](../modules/Media/docs/operations.md) | Media operations runbook: structured logs, queue retries, scheduled cleanup, failure paths |
| [module-generator.md](module-generator.md) | `module:make` usage and module scaffolding |
| [rate-limiting.md](rate-limiting.md) | Throttle configuration (global tiers; auth details in `modules/IAM/README.md`) |
| [rules.md](rules.md) | Core rules mapped to the tests and tools that enforce them |
| [testing.md](testing.md) | Testing conventions: helpers, datasets, describe/it/group, TIA, probes |
| [../modules/IAM/README.md](../modules/IAM/README.md) | IAM: authentication, RBAC, social login, devices (migrated from `docs/auth.md` + `docs/rbac.md`) |
| [../modules/Media/README.md](../modules/Media/README.md) | Media: uploads, image variants, signed URLs |

## Relation Between Documents

```text
PRD (what/why the product needs)      ->  docs/prd/
   decision rationale                 ->  docs/adr/ (why a convention exists)
   execution status                   ->  GitHub issues (cross-PR work and open decisions)
   technical detail                   ->  docs/*.md (how to use/extend)
```

- Requirements in the PRD carry IDs (AUTH-01, IAM-01, ...). Their shipped status is tracked in the PRD tables and the linked GitHub issues.
- Work tracking lives on GitHub: open an issue when work spans multiple pull requests or needs a decision, while a clear single change can go straight to a pull request.
- ADRs are the answer to "why is the code like this?" — read them before changing a settled convention.
- `docs/*.md` are the "how" documents — implementation conventions and usage guides.

## Updating

- New feature with product scope: create `docs/prd/{feature}.md` from `docs/prd/template.md` and link it in the PRD README.
- New settled decision: create `docs/adr/NNNN-<slug>.md` from `docs/adr/template.md` and add it to the index table.
- Keep technical docs current when code conventions change; record the rule in `.ai/rules/` via `record-rule` so agents inherit it.
- Write tracked documentation in English.
