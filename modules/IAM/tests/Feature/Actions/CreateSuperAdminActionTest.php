<?php

declare(strict_types=1);

use App\Enums\UserStatusEnum;
use Illuminate\Validation\ValidationException;
use Modules\IAM\Actions\CreateSuperAdminAction;
use Modules\IAM\Database\Factories\UserFactory;
use Modules\IAM\Models\Role;
use Modules\IAM\Models\User;
use Modules\IAM\Payloads\V1\CreateSuperAdminPayload;
use Spatie\Permission\Exceptions\RoleDoesNotExist;

function createSuperAdmin(string $name, string $email, string $secret): User
{
    return resolve(CreateSuperAdminAction::class)->handle(new CreateSuperAdminPayload(
        name: $name,
        email: $email,
        password: $secret,
    ));
}

beforeEach(function (): void {
    Role::query()->firstOrCreate(['name' => 'super-admin', 'guard_name' => 'sanctum']);
});

it('creates an active verified super-admin with a normalized email', function (): void {
    $user = createSuperAdmin('Root User', ' Root@Example.com ', 'Secret-pass1!');

    expect($user->status)->toBe(UserStatusEnum::Active)
        ->and($user->email_verified_at)->not->toBeNull()
        ->and($user->email)->toBe('root@example.com')
        ->and($user->hasRole('super-admin'))->toBeTrue();
});

it('rejects a duplicate email without creating a user', function (): void {
    UserFactory::new()->createOne(['email' => 'taken@example.com']);
    $count = User::query()->count();

    expect(fn (): User => createSuperAdmin('Root User', 'taken@example.com', 'Secret-pass1!'))
        ->toThrow(ValidationException::class)
        ->and(User::query()->count())->toBe($count);
});

it('rejects the email of a soft-deleted user without creating a user', function (): void {
    UserFactory::new()->createOne(['email' => 'gone@example.com'])->delete();
    $count = User::query()->count();

    expect(fn (): User => createSuperAdmin('Root User', 'gone@example.com', 'Secret-pass1!'))
        ->toThrow(ValidationException::class)
        ->and(User::query()->count())->toBe($count);
});

it('rejects a weak password without creating a user', function (): void {
    expect(fn (): User => createSuperAdmin('Root User', 'root@example.com', 'short'))
        ->toThrow(ValidationException::class)
        ->and(User::query()->where('email', 'root@example.com')->exists())->toBeFalse();
});

it('rolls back the user when the role assignment fails', function (): void {
    Role::query()->where('name', 'super-admin')->delete();

    expect(fn (): User => createSuperAdmin('Root User', 'root@example.com', 'Secret-pass1!'))
        ->toThrow(RoleDoesNotExist::class)
        ->and(User::query()->where('email', 'root@example.com')->exists())->toBeFalse();
});
