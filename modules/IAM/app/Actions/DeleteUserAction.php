<?php

declare(strict_types=1);

namespace Modules\IAM\Actions;

use Illuminate\Support\Facades\DB;
use Modules\IAM\Models\User;
use Modules\IAM\Support\ActiveSuperAdminGuard;
use Throwable;

final readonly class DeleteUserAction
{
    /**
     * @throws Throwable When the deletion transaction fails.
     */
    public function handle(User $user): bool
    {
        return DB::transaction(function () use ($user): bool {
            ActiveSuperAdminGuard::assertRemaining([$user->id]);

            $user->tokens()->delete();

            return $user->delete() ?? false;
        });
    }
}
