<?php

declare(strict_types=1);

namespace Modules\IAM\Actions;

use App\Enums\RoleEnum;
use App\Enums\UserStatusEnum;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\IAM\Models\User;
use Modules\IAM\Payloads\V1\CreateSuperAdminPayload;
use Modules\IAM\Support\SuperAdminRules;

/**
 * Create the first super-admin from operator input.
 *
 * This is the console entry point for the IAM seeder, so validation lives
 * here: there is no Form Request layer for interactive seeding.
 */
final readonly class CreateSuperAdminAction
{
    /**
     * @throws ValidationException When the input is invalid.
     */
    public function handle(CreateSuperAdminPayload $payload): User
    {
        $input = $payload->toArray();
        $input['email'] = Str::lower(trim($input['email']));

        $validator = Validator::make($input, SuperAdminRules::rules());

        /** @var array{name: string, email: string, password: string} $validated */
        $validated = $validator->validate();

        return DB::transaction(function () use ($validated): User {
            $user = new User;
            $user->forceFill([
                'name'              => $validated['name'],
                'email'             => $validated['email'],
                'status'            => UserStatusEnum::Active,
                'email_verified_at' => now(),
                'password'          => Hash::make($validated['password']),
            ]);
            $user->save();

            $user->assignRole(RoleEnum::SuperAdmin->value);

            return $user;
        });
    }
}
