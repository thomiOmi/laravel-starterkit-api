<?php

declare(strict_types=1);

namespace Modules\IAM\Actions;

use Illuminate\Support\Facades\DB;
use Modules\IAM\Models\Role;
use Modules\IAM\Payloads\V1\RolePayload;

final readonly class UpdateRoleAction
{
    public function handle(Role $role, RolePayload $payload): Role
    {
        // The attribute update and the permission sync commit together: a
        // failed sync would otherwise leave the role half updated.
        return DB::transaction(function () use ($role, $payload): Role {
            $attributes = $payload->toArray();
            unset($attributes['guard_name']);

            $role->update($attributes);

            // Null means the key was absent, anything else (including an
            // empty list) replaces the whole permission set.
            if ($payload->permissions !== null) {
                $role->syncPermissions($payload->permissions);
            }

            return $role;
        });
    }
}
