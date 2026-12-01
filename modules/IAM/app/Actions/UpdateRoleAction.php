<?php

declare(strict_types=1);

namespace Modules\IAM\Actions;

use Modules\IAM\Models\Role;
use Modules\IAM\Payloads\V1\RolePayload;

final readonly class UpdateRoleAction
{
    public function handle(Role $role, RolePayload $payload): Role
    {
        $attributes = $payload->toArray();
        unset($attributes['guard_name']);

        $role->update($attributes);

        if ($payload->permissions !== []) {
            $role->syncPermissions($payload->permissions);
        }

        return $role;
    }
}
