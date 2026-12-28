<?php

declare(strict_types=1);

namespace Modules\IAM\Actions;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use InvalidArgumentException;
use Modules\IAM\Models\User;
use Modules\IAM\Payloads\V1\UpdateProfilePayload;
use Modules\IAM\Support\ActiveSuperAdminGuard;
use Throwable;

final readonly class UpdateProfileAction
{
    /**
     * @return array{user: User, verification_required: bool}
     */
    public function handle(User $user, UpdateProfilePayload $payload): array
    {
        $verificationRequired = DB::transaction(function () use ($user, $payload): bool {
            $emailChanged = $payload->email !== null && $payload->email !== $user->email;

            if ($emailChanged) {
                ActiveSuperAdminGuard::assertRemaining([$user->id]);
            }

            if ($payload->name !== null) {
                $user->name = $payload->name;
            }

            if ($emailChanged) {
                $user->email = $payload->email;
                $user->email_verified_at = null;
            }

            $user->save();

            return $emailChanged;
        });

        // Sent after the transaction commits so a rolled-back update never
        // sends a verification mail even when avatar storage later fails.
        if ($verificationRequired) {
            try {
                $user->sendEmailVerificationNotification();
            } catch (Throwable $throwable) {
                Log::warning('Profile email verification notification failed.', [
                    'user_id'   => $user->id,
                    'exception' => $throwable,
                ]);
            }
        }

        // File IO stays outside the transaction: the guard's role lock must
        // not be held while storing the avatar or running image conversions.
        if ($payload->avatarFile instanceof UploadedFile) {
            // Profile avatars deliberately bypass the media.create permission:
            // owner-only, locked to the avatars collection, guarded by the
            // collection mime rules in UploadMediaAction. Single-file
            // replacement removes the previous avatar file.
            $media = $user->addMedia($payload->avatarFile)->toMediaCollection('avatars');

            $user->avatar = $media->getUrl() ?? throw new InvalidArgumentException(__('validation.avatar_unavailable'));

            $user->save();
        }

        return [
            'user'                  => $user,
            'verification_required' => $verificationRequired,
        ];
    }
}
