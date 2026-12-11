<?php

declare(strict_types=1);

use App\Enums\RoleEnum;
use Modules\IAM\Database\Factories\UserFactory;
use Modules\IAM\Models\Role;
use Modules\IAM\Support\ActiveSuperAdminGuard;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

covers(ActiveSuperAdminGuard::class);

beforeEach(function (): void {
    foreach (RoleEnum::cases() as $role) {
        Role::query()->firstOrCreate(['name' => $role->value, 'guard_name' => 'sanctum']);
    }
});

it('does nothing when no active super-admin exists', function (): void {
    $plain = UserFactory::new()->createOne();

    expect(fn () => ActiveSuperAdminGuard::assertRemaining([$plain->id]))
        ->not->toThrow(ConflictHttpException::class);
});

it('does nothing when the removed user is not an active super-admin', function (): void {
    $superAdmin = UserFactory::new()->superAdmin()->createOne();
    $other = UserFactory::new()->createOne();

    expect(fn () => ActiveSuperAdminGuard::assertRemaining([$other->id]))
        ->not->toThrow(ConflictHttpException::class)
        ->and($superAdmin->hasRole(RoleEnum::SuperAdmin->value))->toBeTrue();
});

it('rejects removing the only active super-admin', function (): void {
    $superAdmin = UserFactory::new()->superAdmin()->createOne();

    expect(fn () => ActiveSuperAdminGuard::assertRemaining([$superAdmin->id]))
        ->toThrow(ConflictHttpException::class, 'At least one active, verified super-admin must remain.');
});

it('does not count an unverified super-admin', function (): void {
    $verified = UserFactory::new()->superAdmin()->createOne();
    UserFactory::new()->unverified()->superAdmin()->createOne();

    expect(fn () => ActiveSuperAdminGuard::assertRemaining([$verified->id]))
        ->toThrow(ConflictHttpException::class, 'At least one active, verified super-admin must remain.');
});

it('ignores an unverified target', function (): void {
    $unverified = UserFactory::new()->unverified()->superAdmin()->createOne();

    expect(fn () => ActiveSuperAdminGuard::assertRemaining([$unverified->id]))
        ->not->toThrow(ConflictHttpException::class);
});

it('allows removing one of two active super-admins', function (): void {
    $first = UserFactory::new()->superAdmin()->createOne();
    UserFactory::new()->superAdmin()->createOne();

    expect(fn () => ActiveSuperAdminGuard::assertRemaining([$first->id]))
        ->not->toThrow(ConflictHttpException::class);
});

it('does not count inactive or soft-deleted super-admins', function (): void {
    $inactive = UserFactory::new()->inactive()->superAdmin()->createOne();
    $active = UserFactory::new()->superAdmin()->createOne();
    $deleted = UserFactory::new()->superAdmin()->createOne();
    $deleted->delete();

    expect(fn () => ActiveSuperAdminGuard::assertRemaining([$active->id]))
        ->toThrow(ConflictHttpException::class)
        ->and(fn () => ActiveSuperAdminGuard::assertRemaining([$inactive->id]))
        ->not->toThrow(ConflictHttpException::class)
        ->and(fn () => ActiveSuperAdminGuard::assertRemaining([$deleted->id]))
        ->not->toThrow(ConflictHttpException::class);
});
