<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use Modules\IAM\Http\Controllers\V1\PermissionDeleteController;
use Modules\IAM\Http\Controllers\V1\PermissionListController;
use Modules\IAM\Http\Controllers\V1\PermissionShowController;
use Modules\IAM\Http\Controllers\V1\PermissionUpdateController;
use Modules\IAM\Models\Permission;
use Modules\IAM\Models\Role;

covers([
    PermissionListController::class,
    PermissionShowController::class,
    PermissionUpdateController::class,
    PermissionDeleteController::class,
]);

describe('permission management', function (): void {
    beforeEach(function (): void {
        foreach (PermissionEnum::cases() as $permission) {
            Permission::query()->firstOrCreate(['name' => $permission->value, 'guard_name' => 'sanctum']);
        }

        Permission::query()->firstOrCreate(['name' => 'old.name', 'guard_name' => 'sanctum']);
        Permission::query()->firstOrCreate(['name' => 'taken.name', 'guard_name' => 'sanctum']);

        foreach (RoleEnum::cases() as $role) {
            Role::query()->firstOrCreate(['name' => $role->value, 'guard_name' => 'sanctum']);
        }
    });

    it('lists permissions paginated with the view permission', function (): void {
        $viewer = loginAsUser();
        $viewer->givePermissionTo(PermissionEnum::PermissionView->value);

        $response = $this->getJson('/api/v1/permissions?page[size]=10&page[number]=1');

        assertSuccessResponse($response, 200);
        assertPaginatedResponse($response);
    });

    it('rejects listing without the view permission', function (): void {
        loginAsUser();

        assertProblemResponse($this->getJson('/api/v1/permissions'), 403);
    });

    it('shows a permission with the view permission', function (): void {
        $viewer = loginAsUser();
        $viewer->givePermissionTo(PermissionEnum::PermissionView->value);

        $permission = Permission::query()->where('name', 'old.name')->firstOrFail();

        $response = $this->getJson("/api/v1/permissions/{$permission->id}");

        assertSuccessResponse($response, 200);
        expect($response->json('data.name'))->toBe('old.name');
    });

    it('rejects showing without the view permission', function (): void {
        loginAsUser();
        $permission = Permission::query()->where('name', 'old.name')->firstOrFail();

        assertProblemResponse($this->getJson("/api/v1/permissions/{$permission->id}"), 403);
    });

    it('renames a permission with the edit permission', function (): void {
        $editor = loginAsUser();
        $editor->givePermissionTo(PermissionEnum::PermissionEdit->value);

        $permission = Permission::query()->where('name', 'old.name')->firstOrFail();

        $response = $this->putJson("/api/v1/permissions/{$permission->id}", ['name' => 'new.name']);

        assertSuccessResponse($response, 200);
        expect($response->json('data.name'))->toBe('new.name');
    });

    it('rejects duplicate names on update', function (): void {
        $editor = loginAsUser();
        $editor->givePermissionTo(PermissionEnum::PermissionEdit->value);

        $permission = Permission::query()->where('name', 'old.name')->firstOrFail();

        $response = $this->putJson("/api/v1/permissions/{$permission->id}", ['name' => 'taken.name']);

        assertProblemResponse($response, 422, 'validation');
        $response->assertJsonValidationErrors(['name']);
    });

    it('rejects renaming without the edit permission', function (): void {
        loginAsUser();
        $permission = Permission::query()->where('name', 'old.name')->firstOrFail();

        assertProblemResponse($this->putJson("/api/v1/permissions/{$permission->id}", ['name' => 'x']), 403);
    });

    it('deletes a permission with the delete permission', function (): void {
        $actor = loginAsUser();
        $actor->givePermissionTo(PermissionEnum::PermissionDelete->value);

        $permission = Permission::query()->where('name', 'old.name')->firstOrFail();

        assertSuccessResponse($this->deleteJson("/api/v1/permissions/{$permission->id}"), 200);
        expect(Permission::query()->whereKey($permission->id)->exists())->toBeFalse();
    });

    it('rejects deleting without the delete permission', function (): void {
        loginAsUser();
        $permission = Permission::query()->where('name', 'old.name')->firstOrFail();

        assertProblemResponse($this->deleteJson("/api/v1/permissions/{$permission->id}"), 403);
    });

    it('rejects renaming a canonical permission for every actor', function (): void {
        foreach (RoleEnum::cases() as $role) {
            Role::query()->firstOrCreate(['name' => $role->value, 'guard_name' => 'sanctum']);
        }

        foreach ([RoleEnum::SuperAdmin, RoleEnum::Admin] as $case) {
            $actor = $case === RoleEnum::SuperAdmin ? loginAsSuperAdmin() : loginAsAdmin();
            $actor->givePermissionTo(PermissionEnum::PermissionEdit);
            $permission = Permission::query()->where('name', PermissionEnum::MediaView->value)->firstOrFail();

            assertProblemResponse($this->putJson("/api/v1/permissions/{$permission->id}", [
                'name' => 'renamed.media.view',
            ]), 422, 'validation');
            expect(Permission::query()->whereKey($permission->id)->value('name'))->toBe(PermissionEnum::MediaView->value);
        }
    });

    it('rejects deleting a canonical permission for every actor', function (): void {
        foreach (RoleEnum::cases() as $role) {
            Role::query()->firstOrCreate(['name' => $role->value, 'guard_name' => 'sanctum']);
        }

        foreach ([RoleEnum::SuperAdmin, RoleEnum::Admin] as $case) {
            $actor = $case === RoleEnum::SuperAdmin ? loginAsSuperAdmin() : loginAsAdmin();
            $actor->givePermissionTo(PermissionEnum::PermissionDelete);
            $permission = Permission::query()->where('name', PermissionEnum::UserEdit->value)->firstOrFail();

            assertProblemResponse($this->deleteJson("/api/v1/permissions/{$permission->id}"), 403);
            expect(Permission::query()->whereKey($permission->id)->exists())->toBeTrue();
        }
    });

    it('still allows editing and deleting a custom permission', function (): void {
        $actor = loginAsAdmin();
        $actor->givePermissionTo([PermissionEnum::PermissionEdit, PermissionEnum::PermissionDelete]);

        $permission = Permission::query()->where('name', 'old.name')->firstOrFail();

        assertSuccessResponse($this->putJson("/api/v1/permissions/{$permission->id}", ['name' => 'new.name']), 200);
        assertSuccessResponse($this->deleteJson("/api/v1/permissions/{$permission->id}"), 200);
        expect(Permission::query()->where('name', 'new.name')->exists())->toBeFalse();
    });

    it('keeps routes guarded by a canonical permission working after a rejected rename', function (): void {
        foreach (RoleEnum::cases() as $role) {
            Role::query()->firstOrCreate(['name' => $role->value, 'guard_name' => 'sanctum']);
        }

        $actor = loginAsAdmin();
        $actor->givePermissionTo([PermissionEnum::PermissionEdit, PermissionEnum::RoleEdit]);

        $permission = Permission::query()->where('name', PermissionEnum::RoleEdit->value)->firstOrFail();
        $role = Role::query()->create(['name' => 'custom-route-role', 'guard_name' => 'sanctum']);

        assertProblemResponse($this->putJson("/api/v1/permissions/{$permission->id}", ['name' => 'role.edit.changed']), 422, 'validation');

        assertSuccessResponse($this->putJson("/api/v1/roles/{$role->id}", [
            'name'        => 'custom-route-role',
            'description' => 'Still editable',
        ]), 200);
    });
});
