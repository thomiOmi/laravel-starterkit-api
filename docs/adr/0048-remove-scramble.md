---
status: accepted
date: 2026-12-02
supersedes: [ADR-0043]
superseded_by: null
tags: []
---

# ADR-0048: Remove Scramble for 1.0.0

- Supersedes ADR-0043
## Context

ADR-0043 made Scramble the supported OpenAPI generator. A read-only audit of the exported document compared 60 items across 10 representative endpoints with real HTTP responses. Only 26 items (43.3%) were accurate. The main causes were the `application/problem+json` RFC 9457 error shape (10 items), the `SuccessResponse` envelope (9), invisible permissions and middleware (8), and further status, summary, and naming mismatches (7). All 43 operations were documented with a `200` success code, while register, role create, and media upload actually return `201`. The export produced 23 `SE001 UnknownType` errors and a Redocly lint run reported 13 errors.

No test or CI job depends on Scramble, and no frontend consumes the generated document. The kit uses hand-written contracts (`docs/api-standard.md` and module READMEs) as the source of truth. The ownership history is repeated: extension work was added and removed several times before ADR-0043 adopted the package again. Each referenced commit below was verified with `git show --stat`:

- Add and refine extensions: `ba45839` (38 files, +1504/-120), `c6bbba5` (13 files, +142/-77), `440dc74` (3 files, +90/-50), `59bac0b` (12 files, +409/-161), `6d0c9a1` (9 files, +181/-118).
- Remove extensions and docs: `b6041b8` (47 files, +120/-1756), `7774990` (45 files, +437/-633).
- Decision records: `65b0db4` (skip, 1 file), `d6a5cc1` (ADR-0043, 7 files).

## Decision

Remove `dedoc/scramble` from the 1.0.0 dependency set. Generated OpenAPI documentation is deferred to 1.x; the contract is documented by `docs/api-standard.md`, route conventions, and module READMEs. This supersedes ADR-0043 and effectively restores the ADR-0019 position of skipping generated OpenAPI documentation, now with measured evidence and explicit re-adoption criteria. ADR-0019 keeps its recorded status because its own supersession by ADR-0043 happened historically.

## Consequences

- `GET /docs/api` and `GET /docs/api.json` no longer exist; `config/scramble.php`, the Scramble Boost skill, its `AGENTS.md` block, and the generated-file entries in `.gitignore` are removed.
- No application behavior changes beyond those routes. No test, CI job, migration, or API route changes are needed.
- Reproducing the audit's measurements for a future generator is possible from the export report kept outside the repository.

OpenAPI can be adopted again in 1.x when all of the following hold:

- The generator represents `application/problem+json` RFC 9457 responses and the `SuccessResponse` envelope, including error fields, from application code.
- Success status codes are correct per operation (`201` for create endpoints, `200` elsewhere).
- Authorization middleware and permission/ability requirements are visible in the document.
- A repeat of the same 10-endpoint, 60-item audit scores at least 90% accuracy.
- OpenAPI lint (Redocly) reports zero errors.
- A named owner and a CI step exist to keep the generated document aligned with application code.

## References

- Local audit report: `audit-2-scramble.md` (outside the repository).
- Related decisions: ADR-0019 (skip), ADR-0043 (adopt, superseded here).
