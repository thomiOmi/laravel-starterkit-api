<?php

declare(strict_types=1);

namespace Modules\IAM\Actions;

use App\Enums\RoleEnum;
use App\Enums\UserStatusEnum;
use Illuminate\Auth\Events\Registered;
use Illuminate\Support\Facades\DB;
use Modules\IAM\Models\User;
use Modules\IAM\Payloads\V1\UserPayload;

final readonly class CreateUserAction
{
    public function handle(UserPayload $payload): User
    {
        $user = DB::transaction(function () use ($payload): User {
            $created = User::query()->create([
                ...$payload->toArray(),
                'status' => $payload->status ?? UserStatusEnum::Pending,
            ]);

            $created->assignRole(RoleEnum::User);

            return $created;
        });

        // Fired after commit so a failed role assignment never sends a verification mail.
        if ($user->email_verified_at === null) {
            event(new Registered($user));
        }

        return $user;
    }
}
