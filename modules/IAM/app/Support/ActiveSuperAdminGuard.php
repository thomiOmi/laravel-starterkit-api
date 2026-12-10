<?php

declare(strict_types=1);

namespace Modules\IAM\Support;

use App\Enums\RoleEnum;
use App\Enums\UserStatusEnum;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use LogicException;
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
     * Must run inside a database transaction: the super-admin role row is
     * locked so concurrent removals are serialized, and that lock is only
     * held until the surrounding transaction ends.
     *
     * @param  array<int, string|int>  $userIds
     *
     * @throws ConflictHttpException When no active super-admin would remain.
     * @throws LogicException When called outside a database transaction.
     */
    public static function assertRemaining(array $userIds): void
    {
        throw_if(DB::transactionLevel() === 0, LogicException::class, 'ActiveSuperAdminGuard must be called inside a database transaction.');

        if (! self::query()->whereIn('id', $userIds)->exists()) {
            return;
        }

        self::lockSuperAdminRole();

        // The lock is a current read, but the set is re-read with a locking
        // read as well: under REPEATABLE READ a plain SELECT would keep the
        // snapshot taken before the lock and miss a concurrent removal.
        if (self::query()->whereNotIn('id', $userIds)->lockForUpdate()->first() === null) {
            throw new ConflictHttpException(__('general.last_active_super_admin'));
        }
    }

    /**
     * Lock the super-admin role row for the rest of the transaction.
     */
    private static function lockSuperAdminRole(): void
    {
        Role::query()
            ->where('name', RoleEnum::SuperAdmin->value)
            ->where('guard_name', 'sanctum')
            ->lockForUpdate()
            ->first();
    }

    /**
     * @return Builder<User>
     */
    private static function query(): Builder
    {
        return User::query()
            ->where('status', UserStatusEnum::Active)
            ->whereNotNull('email_verified_at')
            ->whereHas('roles', function (Builder $query): void {
                /** @var Builder<Role> $query */
                $query->where('name', RoleEnum::SuperAdmin->value);
            });
    }
}
