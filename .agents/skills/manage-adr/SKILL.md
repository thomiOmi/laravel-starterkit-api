---
name: manage-adr
description: >
  Record and maintain Architecture Decision Records (ADRs): create a new
  ADR, regenerate or check the ADR index, or supersede an existing ADR.
  Use whenever the user makes or changes an architectural choice, asks
  "why is this code like this", "should we do X or Y", "deviation from a
  past decision", supersedes an ADR, or a decision needs a written
  rationale before coding - also when reviewing existing ADRs or
  deciding whether a convention change needs one. If the request is
  about product requirements instead, use the create-prd skill.
metadata:
  version: "1.1"
---

# Manage ADR

## Purpose

ADRs are the canonical answer to "why is the code like this?". They record the reason behind a settled decision, not just the outcome. Read the relevant ADR before changing a settled convention — if you disagree, write a new ADR that supersedes it rather than silently deviating.

## When to create an ADR

Create one when a decision is settled and any of these apply:

- It changes a convention other modules or developers rely on (routing, response format, auth, middleware, module structure).
- It rejects or supersedes an existing ADR.
- It has a non-obvious rationale someone would otherwise relitigate or accidentally violate.

Do not create ADRs for: bug fixes, implementation details, or anything inferable from the code.

## Format

Every ADR is `docs/adr/NNNN-<kebab-slug>.md` with YAML frontmatter followed by the required section spine in order: `## Context`, `## Decision`, `## Consequences`. Additional headings are allowed after the spine (for example `## Corrections`).

Frontmatter schema (canonical key order; unknown keys are invalid):

```yaml
---
status: proposed        # proposed | accepted | rejected | deprecated | superseded
date: YYYY-MM-DD
revised: YYYY-MM-DD     # only when an accepted decision was corrected with a date
supersedes: []          # ADR numbers this ADR replaces, e.g. [ADR-0031]
superseded_by: null     # ADR number replacing this one, e.g. ADR-0052
tags: [media]           # lowercase kebab-case topics
---
```

## Process

1. **Check for existing decisions first.** Read `docs/adr/README.md` (index) and grep `docs/adr/` for the topic. If a decision already exists, do not duplicate it — extend or supersede it.
2. **Create the file** with `php artisan adr:create "<Title>" --tags=<tags>`. It assigns the next sequential number (never reuse or reorder; gaps such as 0033/0034 stay gaps) and scaffolds frontmatter plus the section spine from `docs/adr/template.md`. If the command is unavailable, copy the template manually with the next number.
3. **Write the ADR** in English, keeping the frontmatter and spine intact:
   - `status: proposed` until the decision is settled, then flip to `accepted` in the same PR that implements it.
   - `## Context`: the problem and environment motivating the decision — include rejected alternatives and why they lost.
   - `## Decision`: start with `Chosen option: ...` when alternatives were considered; otherwise state the change in one or a few sentences.
   - `## Consequences`: what becomes easier and what becomes harder.
4. **Regenerate and verify the index**: run `php artisan adr:index`, then `php artisan adr:index --check`. Never edit the marked index section in `docs/adr/README.md` by hand. A group of ADR problems (invalid status, broken supersede links, missing headings) must make `--check` fail before the PR is opened.
5. **Superseding**: create the new ADR first, then run `php artisan adr:supersede <old> <new>`. It updates only frontmatter in both files (old: `status: superseded` + `superseded_by`; new: `supersedes` entry) and regenerates the index. Record the deviation explicitly in the new ADR's Context/Consequences.
6. **Link from the PRD**: add the ADR number to the Related ADRs field of every PRD it affects (`docs/prd/*.md`).

## Do not

- Do not edit, renumber, rename, or delete existing ADRs. Accepted bodies are immutable history: factual fixes go in a `## Corrections` section, decision changes go in a superseding ADR.
- Do not add frontmatter keys outside the schema, or sections between Context/Decision/Consequences.
- Do not record transient state (what is in progress, who decided) - that belongs in the GitHub issue or pull request that carries the work.
