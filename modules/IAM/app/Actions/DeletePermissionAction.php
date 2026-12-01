<?php

declare(strict_types=1);

namespace Modules\IAM\Actions;

use App\Enums\PermissionEnum;
use Modules\IAM\Models\Permission;

final readonly class DeletePermissionAction
{
    public function handle(Permission $permission): bool
    {
        if (PermissionEnum::tryFrom($permission->name) !== null) {
            return false;
        }

        return $permission->delete() ?? false;
    }
}
