<?php

declare(strict_types=1);

use App\Enums\PermissionEnum;
use App\Enums\RoleEnum;
use App\Enums\UserStatusEnum;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Modules\IAM\Database\Factories\UserFactory;
use Modules\IAM\Http\Controllers\V1\UserCreateController;
use Modules\IAM\Models\Permission;
use Modules\IAM\Models\Role;
use Modules\IAM\Models\User;

covers(UserCreateController::class);

describe('POST /api/v1/users', function (): void {
    beforeEach(function (): void {
        Permission::query()->firstOrCreate(['name' => PermissionEnum::UserCreate->value, 'guard_name' => 'sanctum']);
        Role::query()->firstOrCreate(['name' => RoleEnum::User->value, 'guard_name' => 'sanctum']);
    });

    it('creates a user with the create permission', function (): void {
        $creator = loginAsUser();
        $creator->givePermissionTo(PermissionEnum::UserCreate->value);

        $response = $this->postJson('/api/v1/users', [
            'name'                  => 'Created User',
            'email'                 => 'CREATED@example.com',
            'password'              => 'password123',
            'password_confirmation' => 'password123',
        ]);

        assertSuccessResponse($response, 201);
        expect($response->json('data.email'))->toBe('created@example.com')
            ->and($response->json('data.status'))->toBe(UserStatusEnum::Pending->value);
        // Admin-created users start pending until they verify their email.
    });

    it('assigns the user role and fires Registered after commit', function (): void {
        Event::fake([Registered::class]);
        $creator = loginAsUser();
        $creator->givePermissionTo(PermissionEnum::UserCreate->value);

        $response = $this->postJson('/api/v1/users', [
            'name'                  => 'Event User',
            'email'                 => 'event@example.com',
            'password'              => 'password123',
            'password_confirmation' => 'password123',
        ]);

        assertSuccessResponse($response, 201);
        $created = User::query()->whereKey($response->json('data.id'))->firstOrFail();
        expect($created->hasRole(RoleEnum::User->value))->toBeTrue();
        Event::assertDispatched(fn (Registered $event): bool => $event->user->getAuthIdentifier() === $created->id);
    });

    it('stores a hashed password when creating a user', function (): void {
        $creator = loginAsUser();
        $creator->givePermissionTo(PermissionEnum::UserCreate->value);

        $response = $this->postJson('/api/v1/users', [
            'name'                  => 'Hashed User',
            'email'                 => 'hashed@example.com',
            'password'              => 'password123',
            'password_confirmation' => 'password123',
        ]);

        assertSuccessResponse($response, 201);

        $created = User::query()->whereKey($response->json('data.id'))->firstOrFail();
        expect($created->password)->not->toBe('password123')
            ->and(Hash::check('password123', $created->password ?? ''))->toBeTrue();
    });

    it('rejects duplicate emails', function (): void {
        $creator = loginAsUser();
        $creator->givePermissionTo(PermissionEnum::UserCreate->value);
        UserFactory::new()->createOne(['email' => 'taken@example.com']);

        $response = $this->postJson('/api/v1/users', [
            'name'                  => 'Dup',
            'email'                 => 'taken@example.com',
            'password'              => 'password123',
            'password_confirmation' => 'password123',
        ]);

        assertProblemResponse($response, 422, 'validation');
        $response->assertJsonValidationErrors(['email']);
    });

    it('rejects mixed-script homograph emails', function (): void {
        $creator = loginAsUser();
        $creator->givePermissionTo(PermissionEnum::UserCreate->value);

        $response = $this->postJson('/api/v1/users', [
            'name'                  => 'Homograph',
            'email'                 => "\u{0430}dmin@example.com",
            'password'              => 'password123',
            'password_confirmation' => 'password123',
        ]);

        assertProblemResponse($response, 422, 'validation');
        $response->assertJsonValidationErrors(['email']);
    });

    it('rejects users without the create permission', function (): void {
        loginAsUser();

        assertProblemResponse($this->postJson('/api/v1/users', [
            'name'                  => 'Nope', 'email' => 'nope@example.com', 'password' => 'password123',
            'password_confirmation' => 'password123',
        ]), 403);
    });

    it('rejects unauthenticated requests', function (): void {
        $this->postJson('/api/v1/users')->assertUnauthorized();
    });
});
