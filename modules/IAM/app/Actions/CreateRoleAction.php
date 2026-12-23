<?php

declare(strict_types=1);

namespace Modules\IAM\Actions;

use Illuminate\Support\Facades\DB;
use Modules\IAM\Models\Role;
use Modules\IAM\Payloads\V1\RolePayload;

final readonly class CreateRoleAction
{
    public function handle(RolePayload $payload): Role
    {
        // The role and its permissions commit together: a failed sync would
        // otherwise leave a role without the permissions it was created with.
        return DB::transaction(function () use ($payload): Role {
            /** @var Role $role */
            $role = Role::create($payload->toArray());

            if ($payload->permissions !== null) {
                $role->syncPermissions($payload->permissions);
            }

            return $role;
        });
    }
}
