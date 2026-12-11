<?php

declare(strict_types=1);

namespace Modules\IAM\Actions;

use App\Enums\RoleEnum;
use App\Models\Sanctum\PersonalAccessToken;
use Illuminate\Contracts\Auth\Guard;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\IAM\Models\User;
use Modules\IAM\Support\ActiveSuperAdminGuard;
use Spatie\Permission\Models\Role;

final readonly class BulkDeleteUsersAction
{
    public function __construct(
        private Guard $auth
    ) {}

    /**
     * @param  array<int, string|int>  $ids
     */
    public function handle(array $ids): int
    {
        $ids = array_filter($ids, fn (string|int $id): bool => $id !== $this->auth->id());

        if ($ids === []) {
            return 0;
        }

        /** @var User|null $currentUser */
        $currentUser = $this->auth->user();

        // Resolve the actor's role before the transaction: hasRole() may lazy
        // load the roles relation, and a read inside the transaction would pin
        // the snapshot before the guard can lock.
        $isSuperAdmin = $currentUser !== null && $currentUser->hasRole(RoleEnum::SuperAdmin->value);

        return DB::transaction(function () use ($ids, $isSuperAdmin): int {
            $query = User::query()->whereIn('id', $ids);

            if (! $isSuperAdmin) {
                $query->whereDoesntHave('roles', function (Builder $q): void {
                    /** @var Builder<Role> $q */
                    $q->where('name', RoleEnum::SuperAdmin->value);
                });
            } else {
                // Guard before any other read in this transaction: it locks
                // the role row, and an earlier consistent read would pin the
                // snapshot and hide a concurrent removal.
                ActiveSuperAdminGuard::assertRemaining($ids);
            }

            $userIds = $query->pluck('id');

            if ($userIds->isEmpty()) {
                return 0;
            }

            PersonalAccessToken::query()
                ->where('tokenable_type', (new User)->getMorphClass())
                ->whereIn('tokenable_id', $userIds)
                ->delete();

            /** @var int $count */
            $count = $query->delete();

            return $count;
        });
    }
}
