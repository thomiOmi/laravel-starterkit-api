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
 * Keeps at least one active, verified super-admin in the system.
 */
final readonly class ActiveSuperAdminGuard
{
    /**
     * Assert that removing the given users from the active, verified
     * super-admin set still leaves at least one of them.
     *
     * Must run inside a database transaction and must be its first read: the
     * super-admin role row is locked so concurrent removals are serialized,
     * but an earlier consistent read in the same transaction pins the
     * REPEATABLE READ snapshot and the lock no longer protects the decision.
     * The lock is held until the surrounding transaction ends.
     *
     * @param array<int, string|int> $userIds
     *
     * @throws ConflictHttpException When no active, verified super-admin would remain.
     * @throws LogicException        When called outside a database transaction.
     */
    public static function assertRemaining(array $userIds): void
    {
        throw_if(DB::transactionLevel() === 0, LogicException::class, 'ActiveSuperAdminGuard must be called inside a database transaction.');

        // Lock before any consistent read: REPEATABLE READ pins the snapshot
        // on the first plain SELECT, so a read before this lock could miss a
        // removal that commits while the transaction waits for the lock.
        self::lockSuperAdminRole();

        if (! self::query()->whereIn('id', $userIds)->exists()) {
            return;
        }

        if (self::query()->whereNotIn('id', $userIds)->exists()) {
            return;
        }

        throw new ConflictHttpException(__('general.last_active_super_admin'));
    }

    /**
     * Lock the super-admin role row for the rest of the transaction.
     *
     * The row is selected by name only, matching query(); the kit has a
     * single super-admin role row (guard "sanctum").
     */
    private static function lockSuperAdminRole(): void
    {
        Role::query()
            ->where('name', RoleEnum::SuperAdmin->value)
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
