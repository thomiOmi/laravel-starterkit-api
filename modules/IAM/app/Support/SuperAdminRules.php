<?php

declare(strict_types=1);

namespace Modules\IAM\Support;

use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Modules\IAM\Models\User;

/**
 * Validation rules for creating the first super-admin.
 *
 * Shared by CreateSuperAdminAction and the IAM seeder prompts so both
 * validate the same values.
 */
final class SuperAdminRules
{
    /**
     * @return array{name: array<int, string>, email: array<int, mixed>, password: array<int, mixed>}
     */
    public static function rules(): array
    {
        return [
            'name'     => ['required', 'string', 'max:255'],
            'email'    => ['required', 'string', 'email', 'max:255', Rule::unique(User::class)],
            'password' => ['required', 'string', 'max:255', Password::defaults()],
        ];
    }
}
