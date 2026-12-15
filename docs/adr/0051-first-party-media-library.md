---
status: accepted
date: 2026-12-15
supersedes: []
superseded_by: null
tags: [media]
---

# ADR-0051: First-Party Media Library as a Starterkit Feature
## Context

ADR-0030 built a deliberately lightweight custom Media module inspired by
Spatie Media Library concepts, and ADR-0031 kept image processing free of
new Composer dependencies. PR #490 then expanded the module to a complete
Spatie-parity feature set on first-party Laravel 13 capabilities: polymorphic
collections, conversions, responsive images, placeholders, on-demand
modifiers, signed streaming, remote downloads, and cleanup commands.

The starterkit goes to adopters, not only to this repository. An adopter
who clones the kit gets zero production media features unless the module
ships them. Rebuilding uploads, visibility control, conversions, and
signed private access from scratch is exactly the work the kit exists to
remove. The alternative, installing `spatie/laravel-medialibrary`, was
considered and rejected: its schema and defaults do not match this kit's
contract (ULID morph ownership, explicit private visibility, signed file
routes, processing status), and adopting it would trade first-party
maintenance for a migration and an upgrade treadmill. The kit already
depends on other third-party packages where they fit (`spatie/laravel-permission`,
`intervention/image`); this decision is about fit, not about avoiding
third-party code in principle.

## Decision

Keep the Media module first-party and complete. No
`spatie/laravel-medialibrary` dependency is added. The feature surface
merged in PR #490 is the starterkit contract; new Spatie-style features
are frozen until real adopter usage asks for them. Completeness is paired
with safe, honest defaults for adopters who may not read the source:

- Invalid strategy classes in media config fail loud at resolution time
  instead of silently falling back to a default.
- The default `NullScanner` logs a warning in production so disabled
  malware scanning cannot pass as silent protection.
- SVG uploads stay rejected (blocked extension segment and MIME type);
  documentation must not claim otherwise.
- Bounded on-demand surface: parser caps on modifier values and a
  `media:cleanup --prune-derived` path so the derived cache cannot grow
  without an owner-controlled expiry.

## Consequences

- Positive: adopters get a complete media stack with this kit's API,
  policy, and documentation conventions, with no upstream breaking-change
  exposure and no black-box vendor code for the media domain.
- Negative: the kit maintainer owns every security fix and edge case in
  roughly 8,000 lines of media code and its test suite. That cost is a
  deliberate product decision, reviewed against real usage, not a default.
- The "lightweight subset" scope of ADR-0030/0031 no longer describes the
  module. ADR-0030 was already superseded by ADR-0036; this record
  supersedes the scope claim in ADR-0031 while keeping its
  no-new-dependency outcome for this domain.
- Reconsidering the upstream package later requires a new ADR with a
  schema and API migration plan; it is not a drop-in swap.
