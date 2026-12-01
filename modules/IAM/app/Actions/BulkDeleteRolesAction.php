<?php

declare(strict_types=1);

namespace Modules\IAM\Actions;

use App\Enums\RoleEnum;
use Modules\IAM\Models\Role;
use Spatie\Permission\PermissionRegistrar;

final readonly class BulkDeleteRolesAction
{
    /**
     * @param  array<int, string|int>  $ids
     */
    public function handle(array $ids): int
    {
        /** @var int $count */
        $count = Role::query()->whereIn('id', $ids)
            ->whereNotIn('name', array_map(static fn (RoleEnum $role): string => $role->value, RoleEnum::cases()))
            ->delete();

        // Query-builder deletes bypass the model events that clear Spatie's cache.
        resolve(PermissionRegistrar::class)->forgetCachedPermissions();

        return $count;
    }
}
