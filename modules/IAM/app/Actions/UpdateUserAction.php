<?php

declare(strict_types=1);

namespace Modules\IAM\Actions;

use App\Enums\UserStatusEnum;
use Illuminate\Support\Facades\DB;
use Modules\IAM\Models\User;
use Modules\IAM\Payloads\V1\UserPayload;
use Modules\IAM\Support\ActiveSuperAdminGuard;
use Throwable;

final readonly class UpdateUserAction
{
    /**
     * @throws Throwable When the update transaction fails.
     */
    public function handle(User $user, UserPayload $payload): User
    {
        $emailChanged = $payload->email !== $user->email;

        DB::transaction(function () use ($user, $payload, $emailChanged): void {
            $statusRemovesAccess = $payload->status instanceof UserStatusEnum
                && $payload->status !== UserStatusEnum::Active;

            if ($emailChanged || $statusRemovesAccess) {
                ActiveSuperAdminGuard::assertRemaining([$user->id]);
            }

            $user->fill($payload->toArray());

            if ($emailChanged) {
                $user->email_verified_at = null;
            }

            $user->save();
        });

        // Sent after the transaction commits so a rolled-back update never
        // sends a verification mail.
        if ($emailChanged) {
            $user->sendEmailVerificationNotification();
        }

        return $user;
    }
}
