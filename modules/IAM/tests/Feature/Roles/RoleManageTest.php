<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use Illuminate\Support\Facades\Cache;
use Modules\IAM\Database\Factories\UserFactory;
use Modules\IAM\Http\Controllers\V1\RoleBulkDeleteController;
use Modules\IAM\Http\Controllers\V1\RoleDeleteController;
use Modules\IAM\Http\Controllers\V1\RoleShowController;
use Modules\IAM\Http\Controllers\V1\RoleUpdateController;
use Modules\IAM\Models\Permission;
use Modules\IAM\Models\Role;
use Modules\IAM\Models\User;
use Spatie\Permission\PermissionRegistrar;

covers([
    RoleShowController::class,
    RoleUpdateController::class,
    RoleDeleteController::class,
    RoleBulkDeleteController::class,
]);

beforeEach(function (): void {
    foreach (PermissionEnum::cases() as $permission) {
        Permission::query()->firstOrCreate(['name' => $permission->value, 'guard_name' => 'sanctum']);
    }

    foreach (RoleEnum::cases() as $role) {
        Role::query()->firstOrCreate(['name' => $role->value, 'guard_name' => 'sanctum']);
    }

    Role::query()->firstOrCreate(['name' => 'custom-role', 'guard_name' => 'sanctum']);
});

describe('role management guards', function (): void {
    it('blocks updating the super-admin role for a non-super-admin actor', function (): void {
        $editor = loginAsUser();
        $editor->givePermissionTo(PermissionEnum::RoleEdit->value);

        $superAdmin = Role::query()->where('name', RoleEnum::SuperAdmin->value)->firstOrFail();

        assertProblemResponse($this->putJson("/api/v1/roles/{$superAdmin->id}", [
            'name' => 'renamed-super',
        ]), 403);
    });

    it('updates a normal role with the edit permission', function (): void {
        $editor = loginAsUser();
        $editor->givePermissionTo(PermissionEnum::RoleEdit->value);

        $role = Role::query()->where('name', 'custom-role')->firstOrFail();

        assertSuccessResponse(
            $this->putJson("/api/v1/roles/{$role->id}", ['name' => 'custom-role', 'description' => 'Renamed description']),
            200,
        );
        expect(Role::query()->whereKey($role->id)->value('description'))->toBe('Renamed description');
    });

    it('blocks deleting canonical roles and permits deleting custom roles', function (string $actorRole): void {
        $actor = match ($actorRole) {
            RoleEnum::SuperAdmin->value => loginAsSuperAdmin(),
            RoleEnum::Admin->value      => loginAsAdmin(),
            default                     => loginAsUserRole(),
        };
        $actor->givePermissionTo(PermissionEnum::RoleDelete);

        foreach (RoleEnum::cases() as $case) {
            $role = Role::query()->where('name', $case->value)->firstOrFail();

            assertProblemResponse($this->deleteJson("/api/v1/roles/{$role->id}"), 403);
            expect(Role::query()->whereKey($role->id)->exists())->toBeTrue();
        }

        $custom = Role::query()->create(['name' => 'deletable-role', 'guard_name' => 'sanctum']);

        assertSuccessResponse($this->deleteJson("/api/v1/roles/{$custom->id}"), 200);
        expect(Role::query()->whereKey($custom->id)->exists())->toBeFalse();
    })->with([
        'super-admin' => [RoleEnum::SuperAdmin->value],
        'admin'       => [RoleEnum::Admin->value],
        'user'        => [RoleEnum::User->value],
    ]);
});

describe('canonical role names are immutable', function (): void {
    beforeEach(function (): void {
        Role::query()->firstOrCreate(['name' => 'custom-role', 'guard_name' => 'sanctum']);
    });

    it('rejects renaming a canonical role for every actor', function (string $actorRole): void {
        $actor = $actorRole === RoleEnum::SuperAdmin->value ? loginAsSuperAdmin() : loginAsAdmin();
        $actor->givePermissionTo([PermissionEnum::RoleEdit, PermissionEnum::RoleDelete]);

        foreach (RoleEnum::cases() as $case) {
            $role = Role::query()->where('name', $case->value)->firstOrFail();
            // RolePolicy still blocks a non-super-admin from editing the super-admin role.
            $status = $case === RoleEnum::SuperAdmin && ! $actor->hasRole(RoleEnum::SuperAdmin->value) ? 403 : 422;

            assertProblemResponse($this->putJson("/api/v1/roles/{$role->id}", [
                'name' => 'renamed-'.$case->value,
            ]), $status, $status === 422 ? 'validation' : null);
            expect(Role::query()->whereKey($role->id)->value('name'))->toBe($case->value);
        }

        if ($actor->hasRole(RoleEnum::SuperAdmin->value)) {
            expect(User::query()->whereKey($actor->id)->firstOrFail()->hasRole(RoleEnum::SuperAdmin->value))->toBeTrue();
        }
    })->with([
        'super-admin' => [RoleEnum::SuperAdmin->value],
        'admin'       => [RoleEnum::Admin->value],
    ]);

    it('accepts updating a canonical role with its current name', function (string $actorRole): void {
        $actor = $actorRole === RoleEnum::SuperAdmin->value ? loginAsSuperAdmin() : loginAsAdmin();
        $actor->givePermissionTo(PermissionEnum::RoleEdit);

        $role = Role::query()->where('name', RoleEnum::Admin->value)->firstOrFail();

        assertSuccessResponse($this->putJson("/api/v1/roles/{$role->id}", [
            'name'        => RoleEnum::Admin->value,
            'description' => 'Canonical description',
        ]), 200);
        expect(Role::query()->whereKey($role->id)->value('description'))->toBe('Canonical description');
    })->with([
        'super-admin' => [RoleEnum::SuperAdmin->value],
        'admin'       => [RoleEnum::Admin->value],
    ]);

    it('still allows renaming a custom role', function (): void {
        $actor = loginAsAdmin();
        $actor->givePermissionTo(PermissionEnum::RoleEdit);

        $role = Role::query()->where('name', 'custom-role')->firstOrFail();

        assertSuccessResponse($this->putJson("/api/v1/roles/{$role->id}", ['name' => 'renamed-custom']), 200);
        expect(Role::query()->whereKey($role->id)->value('name'))->toBe('renamed-custom');
    });

    it('skips canonical roles during bulk delete and deletes custom roles', function (string $actorRole): void {
        $actor = $actorRole === RoleEnum::SuperAdmin->value ? loginAsSuperAdmin() : loginAsAdmin();
        $actor->givePermissionTo(PermissionEnum::RoleDelete);

        $canonicalIds = Role::query()->whereIn('name', array_column(RoleEnum::cases(), 'value'))->pluck('id')->all();
        $custom = Role::query()->create(['name' => 'bulk-custom', 'guard_name' => 'sanctum']);

        $response = $this->postJson('/api/v1/roles/bulk/delete', ['ids' => [...$canonicalIds, $custom->id]]);

        assertSuccessResponse($response, 200);
        expect($response->json('data.count'))->toBe(1)
            ->and(Role::query()->whereKey($custom->id)->exists())->toBeFalse();

        foreach ($canonicalIds as $id) {
            expect(Role::query()->whereKey($id)->exists())->toBeTrue();
        }
    })->with([
        'super-admin' => [RoleEnum::SuperAdmin->value],
        'admin'       => [RoleEnum::Admin->value],
    ]);

    it('blocks the rename-then-assign escalation chain', function (): void {
        $admin = loginAsAdmin();
        $admin->givePermissionTo([PermissionEnum::RoleEdit, PermissionEnum::UserEdit]);

        $superAdmin = Role::query()->where('name', RoleEnum::SuperAdmin->value)->firstOrFail();

        assertProblemResponse($this->putJson("/api/v1/roles/{$superAdmin->id}", ['name' => 'renamed-root']), 403);
        assertProblemResponse($this->putJson("/api/v1/users/{$admin->id}/roles", ['roles' => ['renamed-root']]), 422, 'validation');

        expect(User::query()->whereKey($admin->id)->firstOrFail()->hasRole(RoleEnum::SuperAdmin->value))->toBeFalse();
    });

    it('keeps registration working after a rejected user-role delete', function (): void {
        $actor = loginAsAdmin();
        $actor->givePermissionTo(PermissionEnum::RoleDelete);

        $userRole = Role::query()->where('name', RoleEnum::User->value)->firstOrFail();

        assertProblemResponse($this->deleteJson("/api/v1/roles/{$userRole->id}"), 403);

        config()->set('iam.features.self-registration', true);
        $response = $this->postJson('/api/v1/auth/register', [
            'name'                  => 'After Delete Attempt',
            'email'                 => 'after-delete@example.com',
            'password'              => 'password123',
            'password_confirmation' => 'password123',
        ]);

        assertSuccessResponse($response, 201);
        expect(User::query()->where('email', 'after-delete@example.com')->firstOrFail()
            ->hasRole(RoleEnum::User->value))->toBeTrue();
    });

    it('flushes the Spatie cache after a bulk role delete', function (): void {
        $actor = loginAsAdmin();
        $actor->givePermissionTo(PermissionEnum::RoleDelete);

        $permission = Permission::query()->firstOrCreate(['name' => 'temp.capability', 'guard_name' => 'sanctum']);
        $role = Role::query()->create(['name' => 'temp.role', 'guard_name' => 'sanctum']);
        $role->givePermissionTo($permission);

        $holder = UserFactory::new()->createOne();
        $holder->assignRole($role);

        $registrar = resolve(PermissionRegistrar::class);
        $registrar->forgetCachedPermissions();
        $registrar->getPermissions(['name' => 'temp.capability'], true);

        expect(Cache::has($registrar->cacheKey))->toBeTrue()
            ->and(User::query()->whereKey($holder->id)->firstOrFail()->hasRole('temp.role'))->toBeTrue();

        assertSuccessResponse($this->postJson('/api/v1/roles/bulk/delete', ['ids' => [$role->id]]), 200);

        $reloadedHolder = User::query()->whereKey($holder->id)->firstOrFail();
        expect(Cache::has($registrar->cacheKey))->toBeFalse()
            ->and($reloadedHolder->hasRole('temp.role'))->toBeFalse()
            ->and($reloadedHolder->can('temp.capability'))->toBeFalse();
    });
});

describe('role permission updates', function (): void {
    beforeEach(function (): void {
        $editor = loginAsUser();
        $editor->givePermissionTo(PermissionEnum::RoleEdit->value);

        $this->role = Role::query()->create(['name' => 'permission-target', 'guard_name' => 'sanctum']);
        $this->role->givePermissionTo(PermissionEnum::UserView->value);
    });

    it('clears every permission when the update sends an empty list', function (): void {
        assertSuccessResponse($this->putJson("/api/v1/roles/{$this->role->id}", [
            'name'        => 'permission-target',
            'permissions' => [],
        ]), 200);

        expect($this->role->refresh()->permissions)->toBeEmpty();
    });

    it('keeps permissions when the update omits the permissions key', function (): void {
        assertSuccessResponse($this->putJson("/api/v1/roles/{$this->role->id}", [
            'name' => 'permission-target',
        ]), 200);

        expect($this->role->refresh()->permissions)->toHaveCount(1);
    });

    it('accepts a null permissions value and treats it as an empty set', function (): void {
        assertSuccessResponse($this->putJson("/api/v1/roles/{$this->role->id}", [
            'name'        => 'permission-target',
            'permissions' => null,
        ]), 200);

        expect($this->role->refresh()->permissions)->toBeEmpty();
    });
});
