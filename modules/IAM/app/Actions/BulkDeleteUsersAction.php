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

        return DB::transaction(function () use ($ids, $currentUser): int {
            $query = User::query()->whereIn('id', $ids);

            if ($currentUser === null || ! $currentUser->hasRole(RoleEnum::SuperAdmin->value)) {
                $query->whereDoesntHave('roles', function (Builder $q): void {
                    /** @var Builder<Role> $q */
                    $q->where('name', RoleEnum::SuperAdmin->value);
                });
            }

            $userIds = $query->pluck('id');

            if ($userIds->isEmpty()) {
                return 0;
            }

            $targetIds = [];
            foreach ($userIds as $id) {
                if (is_string($id) || is_int($id)) {
                    $targetIds[] = $id;
                }
            }

            ActiveSuperAdminGuard::assertRemaining($targetIds);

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
