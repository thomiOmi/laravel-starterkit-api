<?php

declare(strict_types=1);

namespace Modules\IAM\Models;

use App\Concerns\HasDefaultBehavior;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\UseEloquentBuilder;
use Illuminate\Database\Eloquent\Attributes\UseFactory;
use Illuminate\Database\Eloquent\Attributes\UsePolicy;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Support\Carbon;
use Modules\IAM\Builders\PermissionBuilder;
use Modules\IAM\Database\Factories\PermissionFactory;
use Modules\IAM\Policies\PermissionPolicy;
use Spatie\Permission\Models\Permission as SpatiePermission;

/**
 * @property string      $id
 * @property string      $name
 * @property string      $guard_name
 * @property string|null $description
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'name',
    'guard_name',
    'description',
])]
#[Hidden(['guard_name'])]
#[UseFactory(PermissionFactory::class)]
#[UseEloquentBuilder(PermissionBuilder::class)]
#[UsePolicy(PermissionPolicy::class)]
class Permission extends SpatiePermission
{
    use HasDefaultBehavior;

    /** @use HasFactory<PermissionFactory> */
    use HasFactory;
}
