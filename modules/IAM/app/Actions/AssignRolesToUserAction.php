<?php

declare(strict_types=1);

namespace Modules\IAM\Actions;

use App\Enums\RoleEnum;
use Illuminate\Support\Facades\DB;
use Modules\IAM\Models\User;
use Modules\IAM\Support\ActiveSuperAdminGuard;
use Throwable;

final readonly class AssignRolesToUserAction
{
    /**
     * @param  array<int, string>  $roles
     *
     * @throws Throwable When the role assignment transaction fails.
     */
    public function handle(User $user, array $roles): User
    {
        DB::transaction(function () use ($user, $roles): void {
            if (! in_array(RoleEnum::SuperAdmin->value, $roles, true)) {
                ActiveSuperAdminGuard::assertRemaining([$user->id]);
            }

            $user->syncRoles($roles);
        });

        return $user;
    }
}
