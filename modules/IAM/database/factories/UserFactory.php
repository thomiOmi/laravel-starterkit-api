<?php

declare(strict_types=1);

namespace Modules\IAM\Database\Factories;

use App\Enums\RoleEnum;
use App\Enums\UserStatusEnum;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Modules\IAM\Models\User;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /** Password used by seeded and factory users when no password is given. */
    public const string DEFAULT_PASSWORD = 'Password123!';

    /** The current password being used by the factory. */
    protected static ?string $password;

    protected $model = User::class;

    /**
     * Define the model's default state.
     */
    public function definition(): array
    {
        return [
            'name'              => fake()->name(),
            'email'             => fake()->unique()->safeEmail(),
            'status'            => UserStatusEnum::Active,
            'email_verified_at' => now(),
            'password'          => static::$password ??= Hash::make(self::DEFAULT_PASSWORD),
            'remember_token'    => Str::random(10),
            'avatar'            => null,
            'deleted_at'        => null,
        ];
    }

    /**
     * Indicate that the user's account is pending email verification.
     */
    public function pending(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status'            => UserStatusEnum::Pending,
            'email_verified_at' => null,
        ]);
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes): array => [
            'email_verified_at' => null,
        ]);
    }

    /**
     * Indicate that the user has the Super Admin role.
     *
     * The role must already exist in the database (seed `IAMSeeder` first).
     */
    public function superAdmin(): static
    {
        return $this->withRole(RoleEnum::SuperAdmin);
    }

    /**
     * Indicate that the user has the Admin role.
     *
     * The role must already exist in the database (seed `IAMSeeder` first).
     */
    public function admin(): static
    {
        return $this->withRole(RoleEnum::Admin);
    }

    /**
     * Indicate that the user has the regular User role.
     *
     * The role must already exist in the database (seed `IAMSeeder` first).
     */
    public function user(): static
    {
        return $this->withRole(RoleEnum::User);
    }

    /**
     * Indicate that the user's account is banned.
     */
    public function banned(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => UserStatusEnum::Banned,
        ]);
    }

    /**
     * Indicate that the user's account is suspended.
     */
    public function suspended(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => UserStatusEnum::Suspended,
        ]);
    }

    /**
     * Indicate that the user's account is inactive.
     */
    public function inactive(): static
    {
        return $this->state(fn (array $attributes): array => [
            'status' => UserStatusEnum::Inactive,
        ]);
    }

    /**
     * Indicate that the user is a social login user.
     *
     * @param string $provider The social provider name.
     */
    public function social(string $provider = 'google'): static
    {
        return $this->state(fn (array $attributes): array => [
            'password' => null,
            'avatar'   => fake()->imageUrl(),
        ])->afterCreating(function (User $user) use ($provider): void {
            $user->socialAccounts()->create([
                'provider'    => $provider,
                'provider_id' => fake()->numerify($provider.'-######'),
                'avatar'      => fake()->imageUrl(),
            ]);
        });
    }

    /**
     * Assign the given role to the user after the model is created.
     */
    private function withRole(RoleEnum $role): static
    {
        return $this->afterCreating(
            fn (User $user): User => $user->assignRole($role->value),
        );
    }
}
