<?php

declare(strict_types=1);

namespace Modules\IAM\Support;

use App\Enums\RoleEnum;
use App\Enums\UserStatusEnum;
use Illuminate\Database\Eloquent\Builder;
use Modules\IAM\Models\User;
use Spatie\Permission\Models\Role;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;

/**
 * Keeps at least one active super-admin in the system.
 */
final readonly class ActiveSuperAdminGuard
{
    /**
     * Assert that removing the given users from the active super-admin set
     * still leaves at least one active super-admin.
     *
     * @param  array<int, string|int>  $userIds
     *
     * @throws ConflictHttpException When no active super-admin would remain.
     */
    public static function assertRemaining(array $userIds): void
    {
        $activeSuperAdmins = self::query();

        if (! (clone $activeSuperAdmins)->whereIn('id', $userIds)->exists()) {
            return;
        }

        if (! $activeSuperAdmins->whereNotIn('id', $userIds)->exists()) {
            throw new ConflictHttpException(__('general.last_active_super_admin'));
        }
    }

    /**
     * @return Builder<User>
     */
    private static function query(): Builder
    {
        return User::query()
            ->where('status', UserStatusEnum::Active)
            ->whereHas('roles', function (Builder $query): void {
                /** @var Builder<Role> $query */
                $query->where('name', RoleEnum::SuperAdmin->value);
            });
    }
}
