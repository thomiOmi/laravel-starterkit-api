<?php

declare(strict_types=1);

namespace Modules\IAM\Actions;

use Illuminate\Support\Facades\DB;
use Modules\IAM\Models\User;
use Modules\IAM\Support\ActiveSuperAdminGuard;

final readonly class DeleteUserAction
{
    public function handle(User $user): bool
    {
        ActiveSuperAdminGuard::assertRemaining([$user->id]);

        return DB::transaction(function () use ($user): bool {
            $user->tokens()->delete();

            return $user->delete() ?? false;
        });
    }
}
