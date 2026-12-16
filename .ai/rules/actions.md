---
paths:
  - 'modules/*/app/Actions/**'
---

# Actions

## Goal

Single-responsibility business logic: one `final readonly` class performs exactly one business operation. Called by controllers, called by other actions, or used by services. Inspiration: Fortify Actions.

## Rules

1. `final readonly`, one public `handle()` method, explicitly typed parameters
2. Never receive `Request`; controllers extract data and pass it along
3. No HTTP logic (status codes, redirects, json)
4. Validation happens in the Request layer, not in actions
5. Business errors via `throw_if`/`throw_unless` + domain exceptions (`InvalidArgumentException` maps to 400, `ModelNotFoundException` to 404 for ownership checks)
6. Interdependent multi-step writes (2+ writes) must be wrapped in `DB::transaction` or equivalent (`saveOrFail`/`deleteOrFail` for instances, `syncOrFail`/`attachOrFail` for pivots); single-model writes use plain `create`/`update`/`save`/`delete`
7. No base class/interface for Actions: the structure is a convention enforced by ArchitectureTest, not inheritance; interfaces only for real cross-module polymorphism (see contracts rule)

## Forbidden

- No public methods other than `handle()`
- No HTTP dependencies (Request, Response)
- No Eloquent queries with inline domain conditions in controllers (queries live in actions or builders; pure BaseQueryBuilder whitelist queries may stay in controllers, see controllers rule 3)
- No HTTP helpers (`abort`, `abort_if`, `abort_unless`) in actions
- No `createOrFail` (does not exist in the framework) and no `updateOrFail`/`deleteOrFail` for lookups (they return false silently when the model does not exist)

## Example

```php
final readonly class CreateUserAction
{
    public function handle(UserPayload $payload): User
    {
        return User::create($payload->toArray());
    }
}
```

## Validate explicit storage disks via resolvability, not config
Storage::fake('name') disks are not in config('filesystems.disks'), so disk-existence checks against config reject fakes. Validate explicit disks via Storage::disk() resolvability in try/catch instead.

## Cross-module features via contracts, consumers inject nullable
A module may depend on another module only when it declares the dependency in `module.json` `requires`, and the graph must be acyclic (ADR-0045). Cross-module references are allowed only to the public seams `Contracts`, `Models`, `Concerns`/`Traits` (legacy), and `Rules`; every other layer is internal. For cross-module behaviour, define a contract in `app/Contracts/` (the current shared example is `Identity`, implemented by the IAM `User` model), have the owning module implement it and bind it in its provider, and type-hint optional capabilities as nullable (`?Contract $dependency = null`) so the feature degrades gracefully (throws a localized `InvalidArgumentException`) when the owner module is absent. Laravel's container falls back to the parameter default when an interface has no binding, so no container introspection is needed.
