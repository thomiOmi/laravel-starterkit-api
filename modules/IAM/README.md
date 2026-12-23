# IAM Module — Identity & Access Management

> Core module for authentication, authorization (RBAC), user profiles, device/session management, and social login. Enabled by default (`modules_statuses.json: {"IAM": true}`); may use `Media` (`mortise.json` allowed-use), and Media may use no other module. `User` implements `HasMedia` and uses `InteractsWithMedia`.

## Setup

### Enable / Disable

```bash
# Enable (default)
php artisan module:enable IAM
# Disable (disables all IAM routes, policies, and social auth)
php artisan module:disable IAM
# Status
php artisan module:list
```

Activation is managed by `nwidart/laravel-modules` FileActivator (`modules_statuses.json`). A disabled module is silently ignored (config, migrations, routes skipped).

### Migrate & Seed

```bash
php artisan module:migrate IAM
php artisan db:seed --class="Modules\IAM\Database\Seeders\IAMSeeder"
# Or full seed (creates default roles, permissions, and test users)
php artisan db:seed
# Seeded users use the password you type, or the factory default without a terminal
```

Seeded roles: `super-admin` (Gate::before bypass), `admin` (full CRUD), `user` (`media.create` only; reading and updating their own account is granted by policy, not by permission). Permissions from `PermissionEnum` + `Media` permissions via `IAMSeeder`.

### Configuration

| Key | Default | Env | Description |
|-----|---------|-----|-------------|
| `iam.features.self-registration` | `true` | - | Allow `POST /auth/register` (feature-flag `iam.self-registration`) |
| `auth.verification.expire` | `60` | `AUTH_VERIFICATION_EXPIRE` | Signed email-verify URL lifetime (minutes) |
| `socialite` (Google/GitHub) | - | `GOOGLE_CLIENT_ID`, `GOOGLE_CLIENT_SECRET`, `GITHUB_CLIENT_ID`, `GITHUB_CLIENT_SECRET`, `*_REDIRECT_URI` | OAuth creds per provider |

### Social Auth Setup

**Google:** https://console.cloud.google.com/apis/credentials → OAuth 2.0 Client ID → Authorized redirect `http://localhost:8000/api/v1/auth/social/google/callback`
**GitHub:** https://github.com/settings/developers → OAuth Apps → Callback `http://localhost:8000/api/v1/auth/social/github/callback`

**State binding:** the redirect and link endpoints set an HttpOnly `social_state` cookie, and the callback only accepts a `state` query parameter that matches it. The browser must send that cookie on the callback, so start the flow and complete it in the same browser. A cross-origin frontend must call the redirect endpoint with credentials (for example `credentials: 'include'` in fetch) so the cookie is stored.

**Email matching:** a callback whose provider email matches an existing account is only linked automatically when the provider proves the email is verified (Google `email_verified`, GitHub primary verified email). Otherwise it returns 422 and the user must log in and link the provider from the profile.

Add to `.env`:
```env
GOOGLE_CLIENT_ID=xxx
GOOGLE_CLIENT_SECRET=yyy
GOOGLE_REDIRECT_URI=http://localhost:8000/api/v1/auth/social/google/callback

GITHUB_CLIENT_ID=xxx
GITHUB_CLIENT_SECRET=yyy
GITHUB_REDIRECT_URI=http://localhost:8000/api/v1/auth/social/github/callback
```

## Architecture

### ERD

```mermaid
erDiagram
    users ||--o{ social_accounts : hasMany
    users ||--o{ personal_access_tokens : hasMany
    users }o--o{ roles : HasRoles
    users }o--o{ permissions : HasRoles
    roles }o--o{ permissions : belongsToMany
    users ||--o{ media : uploaded_by

    users {
        ulid id PK
        string name
        string email UK
        string password "nullable"
        string avatar "nullable"
        enum status
        datetime email_verified_at "nullable"
        datetime deleted_at "nullable"
    }
    social_accounts {
        ulid id PK
        ulid user_id FK
        string provider
        string provider_id
        string avatar "nullable"
    }
    roles {
        ulid id PK
        string name "unique with guard_name"
        string guard_name
        text description "nullable"
    }
    permissions {
        ulid id PK
        string name "unique with guard_name"
        string guard_name
        text description "nullable"
    }
    personal_access_tokens {
        ulid id PK
        string tokenable_type
        ulid tokenable_id
        string token
        text abilities
    }
```

Simplified: omits timestamps and some metadata columns.

### Flowchart — Authentication

```mermaid
flowchart TD
    A["POST /auth/register"] --> B{"self-registration enabled?"}
    B -- "No" --> B1["403 Problem"]
    B -- "Yes" --> C["Validate + Create User status=pending"]
    C --> D["Send VerifyEmail signed URL via APP_FRONTEND_URL"]
    E["GET /auth/email/verify/{id}/{hash}?signature=&expires"] --> F{"Valid signed URL?"}
    F -- "No" --> F1["403"]
    F -- "Yes" --> G["Mark email_verified_at, UserObserver -> only Pending becomes Active"]
    H["POST /auth/login"] --> H1["Validate credentials"]
    H1 --> H2["LoginAction -> Sanctum token abilities='*'"]
    H2 --> H3["Return Bearer token"]
    I["POST /auth/forgot-password"] --> I1["Send ResetPassword link via APP_FRONTEND_URL"]
    J["POST /auth/reset-password + token"] --> J1["Reset password"]
    S1["GET /auth/social/{provider}/redirect"] --> S2["SocialRedirectAction -> Socialite URL"]
    S2 --> S3["Browser -> Provider OAuth"]
    S3 --> S4["GET /auth/social/{provider}/callback"]
    S4 --> S5["SocialCallbackAction: match provider+id -> email -> create user password=null -> Sanctum token"]
```

### Flowchart — RBAC

```mermaid
flowchart TD
    Req[Request with Bearer token] --> Auth{auth:sanctum + active + verified?}
    Auth -- No --> 401[401 unauthenticated]
    Auth -- Yes --> Gate{Gate::before super-admin?}
    Gate -- Yes --> Allow[Allow]
    Gate -- No --> Pol{Policy / permission:xxx middleware}
    Pol -- can() false --> 403[403 Problem forbidden]
    Pol -- true --> Ctrl[Controller -> Action -> Resource]
```

### Schema — Layer Map

```mermaid
classDiagram
    class User {
        +HasRoles
        +HasApiTokens
        +socialAccounts() HasMany
        +hasPassword() bool
    }
    class UpdateProfilePayload {
        +UploadedFile avatarFile
    }
    class UpdateProfileAction {
        +handle(User, UpdateProfilePayload) array
    }
    class UserResource {
        +toArray() Array
    }
    class UserPolicy {
        +view() bool
        +delete() bool
    }
    class UserBuilder {
        +allowedFilters String
    }
    User --> UpdateProfilePayload
    UpdateProfilePayload --> UpdateProfileAction
    UpdateProfileAction --> User
    User --> UserResource
    User --> UserPolicy
```

## Endpoints

Base URL: `APP_URL` (see `.env.example`) - all routes prefixed `api/v1` via `RouteServiceProvider` (`api.v1.iam.*`).

### Auth (`/api/v1/auth`)

| Method | Path | Name | Middleware | Description |
|--------|------|------|------------|-------------|
| POST | `/auth/login` | `api.v1.iam.auth.login` | `throttle:auth` | Login, returns Bearer token |
| POST | `/auth/register` | `api.v1.iam.auth.register` | `feature-flag:iam.self-registration`, `throttle:auth`, `idempotency` | Register new user |
| POST | `/auth/forgot-password` | `api.v1.iam.auth.password.forgot` | `throttle:auth` | Send reset link |
| POST | `/auth/reset-password` | `api.v1.iam.auth.password.reset` | `throttle:auth` | Reset with token |
| GET | `/auth/email/verify/{id}/{hash}` | `api.v1.iam.auth.verification.verify` | `auth:sanctum`, `signed`, `throttle:api` | Verify email (signed URL) |
| POST | `/auth/email/verification-notification` | `api.v1.iam.auth.verification.send` | `auth:sanctum`, `active`, `throttle:authenticated`, `ability:users:write` | Re-send verification |
| POST | `/auth/change-password` | `api.v1.iam.auth.password.change` | `auth:sanctum`, `active`, `throttle:authenticated` | Change password |
| POST | `/auth/logout` | `api.v1.iam.auth.logout` | `auth:sanctum`, `active`, `throttle:authenticated`, `ability:auth:manage` | Revoke current token |
| DELETE | `/auth/account` | `api.v1.iam.auth.account.delete` | `auth:sanctum`, `active`, `throttle:authenticated` | Delete own account |
| GET | `/auth/me` | `api.v1.iam.auth.me` | `auth:sanctum`, `active`, `throttle:authenticated`, `ability:users:read` | Get authenticated user |
| PUT | `/auth/me` | `api.v1.iam.auth.me.update` | `auth:sanctum`, `active`, `throttle:authenticated`, `verified` | Update profile (name, email, avatar file upload to avatars collection) |
| GET | `/auth/social/{provider}/redirect` | `api.v1.iam.auth.social.redirect` | `throttle:api` | Get OAuth provider URL |
| GET | `/auth/social/{provider}/callback` | `api.v1.iam.auth.social.callback` | `throttle:api` | Handle OAuth callback |
| GET | `/auth/social/{provider}/link` | `api.v1.iam.auth.social.link` | `auth:sanctum`, `active`, `throttle:authenticated`, `verified` | Link provider to current user |
| DELETE | `/auth/social/{provider}` | `api.v1.iam.auth.social.unlink` | `auth:sanctum`, `active`, `throttle:authenticated`, `verified` | Unlink provider |
| GET | `/auth/devices` | `api.v1.iam.auth.devices.index` | `auth:sanctum`, `active`, `throttle:authenticated`, `verified`, `ability:auth:manage` | List active tokens/devices |
| DELETE | `/auth/devices/{device}` | `api.v1.iam.auth.devices.delete` | `auth:sanctum`, `active`, `throttle:authenticated`, `verified`, `ability:auth:manage` | Revoke device token |
| POST | `/auth/devices/logout-others` | `api.v1.iam.auth.devices.logout-others` | `auth:sanctum`, `active`, `throttle:authenticated`, `verified`, `ability:auth:manage` | Revoke other tokens |

### Users (`/api/v1/users`) — `auth:sanctum`, `active`, `verified`, `throttle:api` + ULID constraint

| Method | Path | Name | Permission | Description |
|--------|------|------|------------|-------------|
| GET | `/users` | `api.v1.iam.user.index` | `user.view` | List paginated, filterable |
| POST | `/users` | `api.v1.iam.user.create` | `user.create` | Create user |
| POST | `/users/bulk/delete` | `api.v1.iam.user.bulk.delete` | `user.delete` | Bulk soft delete |
| POST | `/users/bulk/restore` | `api.v1.iam.user.bulk.restore` | `user.restore` | Bulk restore |
| GET | `/users/{user}` | `api.v1.iam.user.show` | - | Show (self, or another user with `user.view` via policy) |
| PUT | `/users/{user}` | `api.v1.iam.user.update` | - | Update (password not accepted; email change re-verifies) |
| PUT | `/users/{user}/roles` | `api.v1.iam.user.roles.assign` | `user.edit` | Assign roles |
| DELETE | `/users/{user}` | `api.v1.iam.user.delete` | `user.delete` | Soft delete |

`PUT /users/{user}` rejects a `password` field with `422`; use `POST /auth/change-password` (or the forgot/reset flow) instead. When the normalized email actually changes, `email_verified_at` is cleared and a verification notification is sent without changing the account status. Email input on registration and on profile or user updates must pass `email:rfc,spoof`: single-script internationalized addresses such as accented Latin are accepted, while mixed-script addresses are rejected, including a non-Latin local part on a Latin domain. This policy requires the `intl` PHP extension, which the application declares and installs in CI.

By default a regular `user`-role account cannot list users or read another account's profile: `user.view` is not seeded for that role, and self access flows through the `UserPolicy` self branches. Adopters that need a user directory can either grant `user.view` to a role with one `givePermissionTo(PermissionEnum::UserView->value)` line in `IAMSeeder`, or add a separate directory endpoint and resource with minimal fields (no email, status, or roles) plus pagination and rate limiting.

**Upgrading:** `IAMSeeder` is additive (`firstOrCreate` + `givePermissionTo`), so databases seeded before this change keep `user.view` and `media.view` on the `user` role. Revoke them once per environment in interactive tinker; `revokePermissionTo` already flushes the Spatie permission cache for roles. Do not use `tinker --execute` with nested quotes because it breaks in Windows PowerShell.

```text
php artisan tinker
>>> Modules\IAM\Models\Role::findByName('user', 'sanctum')->revokePermissionTo(['user.view', 'media.view']);
```

### Roles (`/api/v1/roles`) — `auth:sanctum`, `active`, `verified`, `throttle:api` + ULID constraint

| Method | Path | Name | Permission |
|--------|------|------|------------|
| GET | `/roles` | `api.v1.iam.role.index` | `role.view` |
| POST | `/roles` | `api.v1.iam.role.create` | `role.create` |
| POST | `/roles/bulk/delete` | `api.v1.iam.role.bulk.delete` | `role.delete` |
| GET | `/roles/{role}` | `api.v1.iam.role.show` | `role.view` |
| PUT | `/roles/{role}` | `api.v1.iam.role.update` | `role.edit` |
| DELETE | `/roles/{role}` | `api.v1.iam.role.delete` | `role.delete` |

### Permissions (`/api/v1/permissions`) — `auth:sanctum`, `active`, `verified`, `throttle:api` + ULID constraint

| Method | Path | Name | Permission |
|--------|------|------|------------|
| GET | `/permissions` | `api.v1.iam.permission.index` | `permission.view` |
| POST | `/permissions` | `api.v1.iam.permission.create` | `permission.create` |
| GET | `/permissions/{permission}` | `api.v1.iam.permission.show` | `permission.view` |
| PUT | `/permissions/{permission}` | `api.v1.iam.permission.update` | `permission.edit` |
| DELETE | `/permissions/{permission}` | `api.v1.iam.permission.delete` | `permission.delete` |

Envelope: `SuccessResponse {status,title,detail,data,meta}` / `ProblemResponse` RFC 9457 — see `docs/api-standard.md`.

An active super-admin is a user with the `super-admin` role, status `Active`, a verified email (`email_verified_at` not null), and no soft delete. At least one must always remain. Operations that would remove the last one return 409 (`application/problem+json`, type `conflict`): self-demotion via `PUT /users/{user}/roles`, changing status to anything other than `Active` or changing the email via `PUT /users/{user}` (an email change clears verification), deleting the last one via `DELETE /auth/account`, and the equivalent role/status/delete operations on any user that is the last one. Bulk user delete skips the actor and uses the same invariant. Updating other fields is still allowed. `Modules\IAM\Support\ActiveSuperAdminGuard` enforces the invariant inside a database transaction and locks the `super-admin` role row, so concurrent removals are serialized: `UpdateUserAction` (when the status leaves `Active` or the email changes), `UpdateProfileAction` (when the email changes), `AssignRolesToUserAction`, `DeleteUserAction`, `DeleteAccountAction`, and `BulkDeleteUsersAction` call it, and a violation uses the `general.last_active_super_admin` message.

Canonical names from `RoleEnum` (`super-admin`, `admin`, `user`) and `PermissionEnum` are code contracts, not editable content. Renaming a canonical role or permission via `PUT` returns 422 on the `name` field; sending the current name is still accepted. The exception is a non-super-admin actor attempting to rename the `super-admin` role: `RolePolicy` still rejects that request with 403 before validation runs. Deleting a canonical role or permission via `DELETE` returns 403 for every actor, including super-admin. Bulk role delete skips every canonical role while still deleting custom roles. Permission assignment to roles (`permissions` on `PUT /roles/{role}`) and role descriptions remain editable. Roles created through the API use `guard_name = sanctum`; updating a role never changes its guard. Bulk role delete flushes the Spatie permission cache so removed roles disappear from cached permission relations.

## cURL Examples

```bash
# Register (if self-registration enabled)
curl -X POST http://localhost:8000/api/v1/auth/register \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -d '{"name":"Alice","email":"alice@example.com","password":"Secret123!@#","password_confirmation":"Secret123!@#"}'

# Login
curl -X POST http://localhost:8000/api/v1/auth/login \
  -H "Content-Type: application/json" \
  -d '{"email":"alice@example.com","password":"Secret123!@#"}'
# => {"status":200,"data":{"access_token":"1|...","token_type":"Bearer"}}

TOKEN="1|..."

# Me
curl http://localhost:8000/api/v1/auth/me \
  -H "Authorization: Bearer $TOKEN" -H "Accept: application/json"

# Update profile (change name + upload avatar file directly; replaces previous avatar)
  curl -X PUT http://localhost:8000/api/v1/auth/me \
    -H "Authorization: Bearer $TOKEN" -H "Accept: application/json" \
    -F "name=Alice Updated" -F "avatar=@me.png"

# List users (paginated, filterable via UserBuilder)
curl "http://localhost:8000/api/v1/users?filter[name]=Alice&sort=-created_at" \
  -H "Authorization: Bearer $TOKEN"

# Create role with permissions
curl -X POST http://localhost:8000/api/v1/roles \
  -H "Authorization: Bearer $TOKEN" -H "Content-Type: application/json" \
  -d '{"name":"editor","permissions":["user.view","user.edit"]}'

# Social redirect (browser or API)
curl http://localhost:8000/api/v1/auth/social/google/redirect \
  -H "Accept: application/json"
# => {"data":{"url":"https://accounts.google.com/o/oauth2/auth?..."}}

# Devices
curl http://localhost:8000/api/v1/auth/devices -H "Authorization: Bearer $TOKEN"
curl -X DELETE http://localhost:8000/api/v1/auth/devices/1 -H "Authorization: Bearer $TOKEN"

# Logout
curl -X POST http://localhost:8000/api/v1/auth/logout -H "Authorization: Bearer $TOKEN"
```

## Customize

- **Permissions/Roles:** Add new values to `App\Enums\PermissionEnum` / `RoleEnum`, run `php artisan db:seed` (creates via `IAMSeeder`). Assign via `UserAssignRolesController` or Spatie `givePermissionTo()`.
- **Policies:** `Modules\IAM\Policies\UserPolicy` registered via `#[UsePolicy]` on `User` model. Add abilities with `Gate` or `#[UsePolicy]`.
- **Feature flag:** `iam.features.self-registration` in `modules/IAM/config/config.php` (merged into `config('iam.features')`) — build-time toggle (edit the config value); middleware `feature-flag:iam.self-registration` reads the merged config, falling back to Pennant only for names the registry does not define.
- **Observer:** `Modules\IAM\Observers\UserObserver` (`#[ObservedBy]`) promotes a `UserStatusEnum::Pending` user to `Active` when `email_verified_at` is set; `Banned`, `Suspended`, and `Inactive` keep their status. When the status changes to a value that does not allow authentication (`Inactive`, `Suspended`, `Banned`), all of that user's Sanctum access tokens are revoked — reactivating the account does not resurrect previously issued tokens.
- **Add endpoint:** Create `app/Http/Controllers/V1/{Action}Controller` (invokable `final readonly`), `app/Actions/{Action}`, `app/Http/Requests/V1/{Action}Request`, `app/Http/Resources`, register route in `routes/V1.php` under `api/v1` prefix.

## Testing

```bash
# All IAM tests
php artisan test --filter="IAM"
# Or by group (if configured)
php artisan test --group=module:iam
# Helpers: loginAsUser(), Storage::fake, Sanctum::actingAs
```

Coverage: Feature tests per endpoint + Unit for `UserBuilder`, `SocialAccount`, actions. See `modules/IAM/tests/`.

## Related Docs

- [API Standard](../../docs/api-standard.md) — envelope shapes
- [Architecture](../../docs/architecture.md) — module anatomy & layer map
- [Rate Limiting](../../docs/rate-limiting.md) — global tiers (`auth`/`api`/`authenticated`); IAM uses `throttle:auth` on login/register
- ADRs: [0004 Identity Contract](../../docs/adr/0004-identity-contract.md), [0006 Gate Policy](../../docs/adr/0006-module-policies-gate-policy.md), [0021 Social Auth](../../docs/adr/0021-social-auth-design.md), [0029 nwidart Modules](../../docs/adr/0029-nwidart-laravel-modules.md)
- OpenAPI documentation is planned for 1.x (ADR-0048); the API contract is currently documented in `docs/api-standard.md` and these module READMEs.
