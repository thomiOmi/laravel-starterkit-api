<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Enums\UserStatusEnum;
use Illuminate\Support\Facades\Notification;
use Modules\IAM\Database\Factories\UserFactory;
use Modules\IAM\Models\Permission;
use Modules\IAM\Models\Role;
use Modules\IAM\Models\User;

beforeEach(function (): void {
    foreach (RoleEnum::cases() as $role) {
        Role::query()->firstOrCreate(['name' => $role->value, 'guard_name' => 'sanctum']);
    }

    foreach (PermissionEnum::cases() as $permission) {
        Permission::query()->firstOrCreate(['name' => $permission->value, 'guard_name' => 'sanctum']);
    }
});

describe('PUT /api/v1/users/{user}/roles', function (): void {
    it('rejects demoting the only active super-admin', function (): void {
        $actor = loginAsSuperAdmin();

        assertProblemResponse(
            $this->putJson("/api/v1/users/{$actor->id}/roles", ['roles' => [RoleEnum::User->value]]),
            409,
            'conflict',
        );

        $fresh = User::query()->whereKey($actor->id)->firstOrFail();
        expect($fresh->hasRole(RoleEnum::SuperAdmin->value))->toBeTrue()
            ->and($fresh->hasRole(RoleEnum::User->value))->toBeFalse();
    });

    it('allows self-demotion when another active super-admin remains', function (): void {
        $actor = loginAsSuperAdmin();
        $other = UserFactory::new()->superAdmin()->createOne();

        assertSuccessResponse(
            $this->putJson("/api/v1/users/{$actor->id}/roles", ['roles' => [RoleEnum::User->value]]),
            200,
        );

        expect(User::query()->whereKey($actor->id)->firstOrFail()->hasRole(RoleEnum::SuperAdmin->value))->toBeFalse()
            ->and(User::query()->whereKey($other->id)->firstOrFail()->hasRole(RoleEnum::SuperAdmin->value))->toBeTrue();
    });
});

describe('PUT /api/v1/users/{user}', function (): void {
    it('rejects blocking the only active super-admin without side effects', function (UserStatusEnum $status): void {
        Notification::fake();
        $actor = loginAsSuperAdmin();
        $actor->createToken('device');

        assertProblemResponse($this->putJson("/api/v1/users/{$actor->id}", [
            'name'   => $actor->name,
            'email'  => $actor->email,
            'status' => $status->value,
        ]), 409, 'conflict');

        $fresh = User::query()->whereKey($actor->id)->firstOrFail();
        expect($fresh->status)->toBe(UserStatusEnum::Active)
            ->and($fresh->tokens()->count())->toBe(1)
            ->and($fresh->hasRole(RoleEnum::SuperAdmin->value))->toBeTrue();

        Notification::assertNothingSent();
    })->with([
        'inactive'  => UserStatusEnum::Inactive,
        'suspended' => UserStatusEnum::Suspended,
        'banned'    => UserStatusEnum::Banned,
        'pending'   => UserStatusEnum::Pending,
    ]);

    it('allows self-deactivation when another active super-admin remains', function (): void {
        $actor = loginAsSuperAdmin();
        UserFactory::new()->superAdmin()->createOne();

        assertSuccessResponse($this->putJson("/api/v1/users/{$actor->id}", [
            'name'   => $actor->name,
            'email'  => $actor->email,
            'status' => UserStatusEnum::Inactive->value,
        ]), 200);

        expect(User::query()->whereKey($actor->id)->firstOrFail()->status)->toBe(UserStatusEnum::Inactive);
    });

    it('still allows editing other fields of the only active super-admin', function (): void {
        $actor = loginAsSuperAdmin();

        assertSuccessResponse($this->putJson("/api/v1/users/{$actor->id}", [
            'name'  => 'Renamed Root',
            'email' => $actor->email,
        ]), 200);

        expect(User::query()->whereKey($actor->id)->firstOrFail()->name)->toBe('Renamed Root');
    });

    it('does not count an inactive super-admin as the remaining one', function (): void {
        $actor = loginAsSuperAdmin();
        UserFactory::new()->inactive()->superAdmin()->createOne();

        assertProblemResponse($this->putJson("/api/v1/users/{$actor->id}", [
            'name'   => $actor->name,
            'email'  => $actor->email,
            'status' => UserStatusEnum::Inactive->value,
        ]), 409, 'conflict');
    });
});

describe('DELETE /api/v1/users/{user} and bulk delete', function (): void {
    it('allows a super-admin to delete another super-admin when one remains', function (): void {
        $actor = loginAsSuperAdmin();
        $target = UserFactory::new()->superAdmin()->createOne();

        assertSuccessResponse($this->deleteJson("/api/v1/users/{$target->id}"), 200);

        expect(User::query()->whereKey($target->id)->exists())->toBeFalse()
            ->and(User::query()->whereKey($actor->id)->exists())->toBeTrue();
    });

    it('keeps the existing self-delete and non-super-admin guard behavior', function (): void {
        $actor = loginAsSuperAdmin();
        $actor->givePermissionTo(PermissionEnum::UserDelete);

        assertProblemResponse($this->deleteJson("/api/v1/users/{$actor->id}"), 403);
        expect(User::query()->whereKey($actor->id)->exists())->toBeTrue();
    });

    it('allows bulk delete of another super-admin when the actor remains', function (): void {
        $actor = loginAsSuperAdmin();
        $target = UserFactory::new()->superAdmin()->createOne();

        $response = $this->postJson('/api/v1/users/bulk/delete', ['ids' => [$target->id]]);

        assertSuccessResponse($response, 200);
        expect($response->json('data.count'))->toBe(1)
            ->and(User::query()->whereKey($target->id)->exists())->toBeFalse()
            ->and(User::query()->whereKey($actor->id)->exists())->toBeTrue();
    });

    it('keeps the old bulk behavior for a non-super-admin actor', function (): void {
        $actor = loginAsAdmin();
        $actor->givePermissionTo(PermissionEnum::UserDelete);

        $superAdmin = UserFactory::new()->superAdmin()->createOne();

        $response = $this->postJson('/api/v1/users/bulk/delete', ['ids' => [$superAdmin->id]]);

        assertSuccessResponse($response, 200);
        expect($response->json('data.count'))->toBe(0)
            ->and(User::query()->whereKey($superAdmin->id)->exists())->toBeTrue();
    });

    it('still skips the actor during bulk delete', function (): void {
        $actor = loginAsSuperAdmin();
        $target = UserFactory::new()->superAdmin()->createOne();

        $response = $this->postJson('/api/v1/users/bulk/delete', ['ids' => [$actor->id, $target->id]]);

        assertSuccessResponse($response, 200);
        expect($response->json('data.count'))->toBe(1)
            ->and(User::query()->whereKey($actor->id)->exists())->toBeTrue()
            ->and(User::query()->whereKey($target->id)->exists())->toBeFalse();
    });
});

describe('DELETE /api/v1/auth/account', function (): void {
    it('rejects deleting the only active super-admin account without side effects', function (): void {
        $user = UserFactory::new()->superAdmin()->createOne(['password' => bcrypt('audit-password')]);
        loginAsSuperAdmin($user);
        $user->createToken('device');

        assertProblemResponse($this->deleteJson('/api/v1/auth/account', [
            'password' => 'audit-password',
        ]), 409, 'conflict');

        $fresh = User::query()->whereKey($user->id)->firstOrFail();
        expect($fresh->deleted_at)->toBeNull()
            ->and($fresh->tokens()->count())->toBe(1);
    });

    it('allows deleting own account when another active super-admin remains', function (): void {
        $user = UserFactory::new()->superAdmin()->createOne(['password' => bcrypt('audit-password')]);
        $other = UserFactory::new()->superAdmin()->createOne();
        loginAsSuperAdmin($user);

        assertSuccessResponse($this->deleteJson('/api/v1/auth/account', [
            'password' => 'audit-password',
        ]), 200);

        expect(User::withTrashed()->find($user->id)?->deleted_at)->not->toBeNull()
            ->and(User::query()->whereKey($other->id)->exists())->toBeTrue();
    });
});

it('keeps non-super-admin behavior unchanged', function (): void {
    $actor = loginAsUser();

    assertProblemResponse($this->putJson("/api/v1/users/{$actor->id}", [
        'name'   => $actor->name,
        'email'  => $actor->email,
        'status' => UserStatusEnum::Banned->value,
    ]), 422, 'validation');
});

describe('verified super-admin set', function (): void {
    it('rejects changing the email of the only verified super-admin', function (): void {
        $actor = loginAsSuperAdmin();

        assertProblemResponse($this->putJson("/api/v1/users/{$actor->id}", [
            'name'  => $actor->name,
            'email' => 'new-root@example.com',
        ]), 409, 'conflict');

        $fresh = User::query()->whereKey($actor->id)->firstOrFail();
        expect($fresh->email)->toBe($actor->email)
            ->and($fresh->email_verified_at)->not->toBeNull();
    });

    it('allows changing the email when another verified super-admin remains', function (): void {
        Notification::fake();
        $actor = loginAsSuperAdmin();
        UserFactory::new()->superAdmin()->createOne();

        assertSuccessResponse($this->putJson("/api/v1/users/{$actor->id}", [
            'name'  => $actor->name,
            'email' => 'new-root@example.com',
        ]), 200);

        expect(User::query()->whereKey($actor->id)->firstOrFail()->email_verified_at)->toBeNull();
    });

    it('rejects demoting the only verified super-admin when another is unverified', function (): void {
        $actor = loginAsSuperAdmin();
        UserFactory::new()->unverified()->superAdmin()->createOne();

        assertProblemResponse($this->putJson("/api/v1/users/{$actor->id}/roles", [
            'roles' => [RoleEnum::User->value],
        ]), 409, 'conflict');
    });

    it('rejects deleting the only verified super-admin account when another is unverified', function (): void {
        $user = UserFactory::new()->superAdmin()->createOne(['password' => bcrypt('audit-password')]);
        UserFactory::new()->unverified()->superAdmin()->createOne();
        loginAsSuperAdmin($user);

        assertProblemResponse($this->deleteJson('/api/v1/auth/account', [
            'password' => 'audit-password',
        ]), 409, 'conflict');
    });

    it('does not affect a non-super-admin email change', function (): void {
        $user = loginAsUser();

        assertSuccessResponse($this->putJson("/api/v1/users/{$user->id}", [
            'name'  => $user->name,
            'email' => 'plain-new@example.com',
        ]), 200);
    });
});

describe('PUT /api/v1/auth/me', function (): void {
    it('rejects changing the email of the only verified super-admin', function (): void {
        $actor = loginAsSuperAdmin();

        assertProblemResponse($this->putJson('/api/v1/auth/me', [
            'email' => 'new-profile@example.com',
        ]), 409, 'conflict');

        $fresh = User::query()->whereKey($actor->id)->firstOrFail();
        expect($fresh->email)->toBe($actor->email)
            ->and($fresh->email_verified_at)->not->toBeNull();
    });

    it('allows changing the email when another verified super-admin remains', function (): void {
        Notification::fake();
        $actor = loginAsSuperAdmin();
        UserFactory::new()->superAdmin()->createOne();

        assertSuccessResponse($this->putJson('/api/v1/auth/me', [
            'email' => 'new-profile@example.com',
        ]), 200);

        expect(User::query()->whereKey($actor->id)->firstOrFail()->email_verified_at)->toBeNull();
    });

    it('does not affect a non-super-admin email change', function (): void {
        $user = loginAsUser();

        assertSuccessResponse($this->putJson('/api/v1/auth/me', [
            'email' => 'plain-profile@example.com',
        ]), 200);

        expect(User::query()->whereKey($user->id)->firstOrFail()->email_verified_at)->toBeNull();
    });
});
