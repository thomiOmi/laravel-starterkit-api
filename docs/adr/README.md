# Architecture Decision Records

This directory records architecture decisions (ADR) for the Laravel Starterkit API in the [Nygard format](https://cognitect.com/blog/2011/11/15/documenting-architecture-decisions). Each decision is one file, numbered in decision order.

## Index

| ID | Decision | Status | Date |
|----|----------|--------|------|
| [0001](0001-sanctum-bearer-tokens-over-jwt.md) | Sanctum Bearer Tokens over JWT | Accepted | 2026-08-03 |
| [0002](0002-ulid-only-primary-keys.md) | ULID-Only Primary Keys | Accepted | 2026-08-03 |
| [0003](0003-no-ip-user-agent-encryption.md) | No IP / User-Agent Encryption | Accepted | 2026-08-03 |
| [0004](0004-identity-contract.md) | Identity Contract for User Type-Hinting | Superseded by ADR-0045 | 2026-08-03 |
| [0005](0005-app-shared-vocabulary.md) | `app/` Is Shared Vocabulary and Contract | Superseded by ADR-0045 | 2026-08-07 |
| [0006](0006-module-policies-gate-policy.md) | Module Policies via `Gate::policy` | Superseded by ADR-0049 | 2026-08-08 |
| [0007](0007-iam-enums-in-app.md) | IAM Enums Stay in `app/Enums` | Accepted | 2026-08-07 |
| [0008](0008-single-route-discovery.md) | Single Route Discovery via RouteServiceProvider | Superseded by ADR-0029 | 2026-08-08 |
| [0009](0009-plain-abstract-readonly-controller.md) | Plain Abstract Readonly Controller Base | Accepted | 2026-08-08 |
| [0010](0010-typed-config-access.md) | Typed Config Access | Accepted | 2026-08-08 |
| [0011](0011-response-headers-parity.md) | Response Headers Parity Without a Shared Trait | Accepted | 2026-08-08 |
| [0012](0012-middleware-alias-in-provider.md) | Middleware Aliases in Module Service Provider | Accepted | 2026-08-08 |
| [0013](0013-native-enum-labels.md) | Native Enum Labels | Accepted | 2026-08-08 |
| [0014](0014-like-wildcard-full-scan.md) | LIKE Wildcard Full Scan Accepted | Accepted | 2026-08-09 |
| [0015](0015-media-storage-module.md) | Media Storage as First Feature Module | Accepted | 2026-08-09 |
| [0016](0016-accounting-rejected-module.md) | Accounting Rejected as a Module | Accepted | 2026-08-09 |
| [0017](0017-dead-code-removal.md) | Dead Code Branches Removed | Accepted | 2026-08-08 |
| [0018](0018-idempotency-opt-in-per-route.md) | Idempotency Keys Opt-In Per Route | Accepted | 2026-08-11 |
| [0019](0019-scramble-skipped.md) | Scramble OpenAPI Docs Skipped | Superseded by ADR-0043 | 2026-08-10 |
| [0020](0020-single-iam-seeder.md) | Single IAM Seeder | Accepted | 2026-08-07 |
| [0021](0021-social-auth-design.md) | Social Auth Design (Pivot, Stateless State, Email Binding) | Accepted | 2026-08-09 |
| [0022](0022-feature-flag-middleware.md) | Custom EnsureFeatureIsActive over Native Pennant | Accepted | 2026-08-10 |
| [0023](0023-tenancy-opt-in-organization-module.md) | Tenancy as an Opt-In Organization Module (Single Database) | Superseded by ADR-0042 | 2026-08-11 |
| [0024](0024-module-registry-allow-list.md) | Module Registry Allow-List Without Environment Toggle | Superseded by ADR-0029 | 2026-08-11 |
| [0025](0025-global-users-organization-membership.md) | Global Users With Organization Membership (Single-DB Data Model) | Superseded by ADR-0042 | 2026-08-11 |
| [0026](0026-rules-coverage-decisions.md) | Rules Coverage Decisions (G5) | Accepted | 2026-08-14 |
| [0027](0027-module-anatomy-migration-and-api-v2.md) | Module Anatomy Migration Timing and API V2 Versioning | Accepted | 2026-08-14 |
| [0028](0028-ensure-email-is-verified-override.md) | EnsureEmailIsVerified Overrides the Native `verified` Middleware | Accepted | 2026-08-14 |
| [0029](0029-nwidart-laravel-modules.md) | Standardize on nwidart/laravel-modules | Accepted | 2026-08-17 |
| [0030](0030-custom-media-module.md) | Custom Media Module Inspired by Spatie Media Library | Superseded by ADR-0036 | 2026-08-23 |
| [0031](0031-first-party-image-processing.md) | First-Party Image Processing and On-The-Fly Variants | Accepted | 2026-08-26 |
| [0032](0032-signed-media-events-cached-variants.md) | Signed Media URLs, Media Events, and Cached Variants | Accepted | 2026-08-26 |
| [0035](0035-variant-query-removed.md) | Remove Variant Query Endpoint in Favor of Path Modifiers | Accepted | 2026-09-03 |
| [0036](0036-media-polymorphic-squash.md) | Media Polymorphic Squash, Trait, Conversions and Single-File Avatars | Accepted | 2026-08-30 |
| [0037](0037-media-opsi-b-collection-filename-structure.md) | Media Option B Full Replacement ULID collection/file_name + Structure Cleanup | Partially superseded by ADR-0039 (path generation) | 2026-09-03 |
| [0038](0038-responsive-images.md) | Responsive Images Generation Design | Partially superseded by ADR-0039 (path generation) | 2026-09-04 |
| [0039](0039-media-path-generator-owns-original-path-only.md) | MediaPathGenerator Owns Only the Original Path, MediaPrefix Owns Every Path | Superseded by ADR-0040 | 2026-10-05 |
| [0040](0040-media-path-generator-owns-derivative-directories.md) | MediaPathGenerator Owns Derivative Directories | Accepted | 2026-10-13 |
| [0041](0041-upload-original-writes-through-path-generator.md) | Upload Original Writes Resolve Through the Path Generator | Accepted | 2026-10-13 |
| [0042](0042-tenancy-deferred-organization-module-removed.md) | Tenancy Deferred: Organization Module Removed | Accepted | 2026-10-19 |
| [0043](0043-scramble-generates-the-openapi-document.md) | Scramble Generates the OpenAPI Document | Superseded by ADR-0048 | 2026-10-19 |
| [0044](0044-adopter-target-and-customization-points.md) | Adopter Target and Customization Points | Proposed | 2026-10-26 |
| [0045](0045-module-boundaries.md) | Module Boundaries | Accepted | 2026-11-07 |
| [0046](0046-wrapper-classification.md) | First-Party Wrapper Classification (G2) | Accepted | 2026-11-23 |
| [0047](0047-media-readiness-decisions.md) | Media Readiness Decisions for 1.0.0 | Accepted | 2026-11-25 |
| [0048](0048-remove-scramble.md) | Remove Scramble for 1.0.0 | Accepted | 2026-12-02 |
| [0049](0049-module-policies-use-policy-attribute.md) | Module Policies Bound with `#[UsePolicy]` | Accepted | 2026-12-08 |
| [0050](0050-single-action-controllers.md) | Single-Action Controllers | Accepted | 2026-12-12 |
| [0051](0051-first-party-media-library.md) | First-Party Media Library as a Starterkit Feature | Accepted | 2026-12-15 |

## Process

- A new ADR starts from `template.md`.
- Number sequentially; do not reuse or reorder numbers (Superseded decisions keep their number and point to the replacement).
- Status values: `Proposed`, `Accepted`, `Deprecated`, `Superseded by ADR-NNNN`.
- Numbers are assigned sequentially: the next number is the highest number in the index plus one. `0033` and `0034` are a known gap (never committed, verified against full history on 2026-10-05); they are not reserved and must not be reused.
- Record the decision when it is settled, with the reason ("why") — not just the outcome.
- Migrated from legacy decision tables on 2026-08-11; those working files are no longer the decision source of truth.