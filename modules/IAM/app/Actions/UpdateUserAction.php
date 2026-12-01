<?php

declare(strict_types=1);

namespace Modules\IAM\Actions;

use App\Enums\UserStatusEnum;
use Modules\IAM\Models\User;
use Modules\IAM\Payloads\V1\UserPayload;
use Modules\IAM\Support\ActiveSuperAdminGuard;

final readonly class UpdateUserAction
{
    public function handle(User $user, UserPayload $payload): User
    {
        if ($payload->status instanceof UserStatusEnum && $payload->status !== UserStatusEnum::Active) {
            ActiveSuperAdminGuard::assertRemaining([$user->id]);
        }

        $emailChanged = $payload->email !== $user->email;

        $user->fill($payload->toArray());

        if ($emailChanged) {
            $user->email_verified_at = null;
        }

        $user->save();

        if ($emailChanged) {
            $user->sendEmailVerificationNotification();
        }

        return $user;
    }
}
