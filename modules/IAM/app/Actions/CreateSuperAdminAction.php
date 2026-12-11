<?php

declare(strict_types=1);

namespace Modules\IAM\Actions;

use App\Enums\RoleEnum;
use App\Enums\UserStatusEnum;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use Modules\IAM\Models\User;

/**
 * Create the first super-admin from operator input.
 *
 * This is the console entry point for the IAM seeder, so validation lives
 * here: there is no Form Request layer for interactive seeding.
 */
final readonly class CreateSuperAdminAction
{
    /**
     * @param  array{name: string, email: string, password: string, password_confirmation: string}  $input
     *
     * @throws ValidationException When the input is invalid.
     */
    public function handle(array $input): User
    {
        $input['email'] = Str::lower(trim($input['email']));

        $validator = Validator::make($input, [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255', Rule::unique(User::class)],
            'password' => ['required', 'string', 'max:255', 'confirmed', Password::defaults()],
        ]);

        /** @var array{name: string, email: string, password: string} $validated */
        $validated = $validator->validate();

        $user = new User;
        $user->forceFill([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'status' => UserStatusEnum::Active,
            'email_verified_at' => now(),
            'password' => Hash::make($validated['password']),
        ]);
        $user->save();

        $user->assignRole(RoleEnum::SuperAdmin->value);

        return $user;
    }
}
