<?php

declare(strict_types=1);

namespace Modules\IAM\Actions;

use App\Enums\RoleEnum;
use App\Enums\UserStatusEnum;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Laravel\Socialite\Two\InvalidStateException;
use Laravel\Socialite\Two\User as SocialiteUser;
use Modules\IAM\Models\SocialAccount;
use Modules\IAM\Models\User;
use Modules\IAM\Services\UserAuthorizationService;
use Modules\IAM\Support\SocialProviders;
use Modules\IAM\Support\SocialState;
use Throwable;

final readonly class SocialCallbackAction
{
    /** Providers supported by the social flow, shared with the other actions. */
    private const array ALLOWED_PROVIDERS = SocialProviders::ALLOWED;

    public function __construct(
        private UserAuthorizationService $authorization,
    ) {}

    /**
     * Complete a stateless OAuth callback: exchange the code for a user,
     * link or create the account, and mint an access token.
     *
     *
     * @param string|null $browserState The state cookie sent by the browser.
     *
     * @throws InvalidArgumentException When the provider is unsupported or
     *                                  the state cannot be verified.
     * @throws ValidationException      When the resolved account is not allowed to authenticate.
     * @throws Throwable                When the account transaction fails.
     *
     * @return array{user: User, access_token: string, token_type: string, expires_at: ?string, expires_in: ?int}
     */
    public function handle(string $provider, string $state, ?string $browserState, string $ipAddress, ?string $userAgent): array
    {
        if (! in_array($provider, self::ALLOWED_PROVIDERS, true)) {
            throw new InvalidArgumentException(__('validation.social_provider_invalid'));
        }

        $payload = SocialState::verify($state, $browserState);

        /** @var AbstractProvider $driver */
        $driver = Socialite::driver($provider);

        try {
            /** @var SocialiteUser $socialUser */
            $socialUser = $driver->stateless()->user();
        } catch (InvalidStateException) {
            throw new InvalidArgumentException(__('iam::auth.social_denied'));
        }

        if ($payload['action'] === 'link') {
            $user = DB::transaction(fn (): User => $this->linkAccount($provider, $socialUser, $payload));
        } else {
            try {
                $user = DB::transaction(fn (): User => $this->loginOrCreate($provider, $socialUser));
            } catch (UniqueConstraintViolationException) {
                // A concurrent callback can commit the social row after the existence check.
                $user = DB::transaction(fn (): User => $this->loginOrCreate($provider, $socialUser));
            }
        }

        $token = $this->authorization->createAccessToken(
            $user,
            $provider.'-social-login',
            $ipAddress,
            $userAgent,
        );

        return [
            'user' => $user,
            ...$token,
        ];
    }

    /**
     * @param array{action: string, user_id?: string, exp: int} $payload
     */
    private function linkAccount(string $provider, SocialiteUser $socialUser, array $payload): User
    {
        if (! is_string($payload['user_id'] ?? null)) {
            throw new InvalidArgumentException(__('validation.social_state_invalid'));
        }

        $userId = $payload['user_id'];

        $user = User::query()->find($userId);

        if ($user === null) {
            throw new InvalidArgumentException(__('validation.social_state_invalid'));
        }

        // The status can change between the redirect and this callback.
        $this->ensureCanAuthenticate($user);

        $existing = SocialAccount::query()
            ->where('provider', $provider)
            ->where('provider_id', $socialUser->getId())
            ->first();

        if ($existing !== null) {
            throw new InvalidArgumentException(__('validation.social_account_exists'));
        }

        try {
            SocialAccount::query()->create([
                'user_id'     => $user->id,
                'provider'    => $provider,
                'provider_id' => $socialUser->getId(),
            ]);
        } catch (UniqueConstraintViolationException) {
            // Another request linked the same provider to this user between
            // the check above and this insert.
            throw new InvalidArgumentException(__('validation.social_account_exists'));
        }

        return $user;
    }

    private function loginOrCreate(string $provider, SocialiteUser $socialUser): User
    {
        $providerId = $socialUser->getId();

        $existing = SocialAccount::query()
            ->where('provider', $provider)
            ->where('provider_id', $providerId)
            ->first();

        if ($existing !== null) {
            $user = $existing->user()->withTrashed()->firstOrFail();

            $this->ensureCanAuthenticate($user);

            return $user;
        }

        $rawEmail = $socialUser->getEmail();
        $email = is_string($rawEmail) && $rawEmail !== ''
            ? Str::of($rawEmail)->trim()->lower()->value()
            : null;
        $verifiedEmail = $email !== null && $this->providerVerifiesEmail($provider, $socialUser);

        if ($email !== null) {
            // A soft-deleted account keeps its email reserved by the unique
            // index, so it must be resolved explicitly instead of falling
            // through to a duplicate insert.
            $user = User::withTrashed()
                ->where('email', $email)
                ->first();

            if ($user !== null) {
                $this->ensureCanAuthenticate($user);

                if (! $verifiedEmail) {
                    throw ValidationException::withMessages([
                        'email' => [__('iam::auth.social_email_unverified')],
                    ]);
                }

                // The provider proves ownership of the email, so an existing
                // unverified account is bound and verified on the spot.
                if ($user->email_verified_at === null) {
                    $user->forceFill(['email_verified_at' => now()])->save();
                }

                SocialAccount::query()->create([
                    'user_id'     => $user->id,
                    'provider'    => $provider,
                    'provider_id' => $providerId,
                ]);

                return $user;
            }
        }

        $user = new User([
            'name'     => $socialUser->getName() ?? $socialUser->getNickname() ?? 'Social User',
            'email'    => $email ?? "$provider-$providerId@social.local",
            'password' => null,
            'avatar'   => $socialUser->getAvatar(),
            'status'   => UserStatusEnum::Active,
        ]);

        if ($verifiedEmail) {
            $user->forceFill(['email_verified_at' => now()]);
        }

        $user->save();

        $this->storeProviderAvatar($user, $socialUser->getAvatar());

        $user->assignRole(RoleEnum::User);

        SocialAccount::query()->create([
            'user_id'     => $user->id,
            'provider'    => $provider,
            'provider_id' => $providerId,
        ]);

        return $user;
    }

    /**
     * Mirror a provider avatar into the local avatars collection.
     *
     * The remote URL remains the fallback when the guarded download fails, so
     * an avatar outage never blocks an otherwise valid social login.
     */
    private function storeProviderAvatar(User $user, ?string $avatarUrl): void
    {
        if ($avatarUrl === null || $avatarUrl === '') {
            return;
        }

        try {
            $avatarPath = parse_url($avatarUrl, PHP_URL_PATH);
            $filename = is_string($avatarPath) && $avatarPath !== '' ? basename($avatarPath) : 'avatar';
            $media = $user->addMediaFromUrl($avatarUrl, $filename)->toMediaCollection('avatars');
            $url = $media->getUrl() ?? throw new InvalidArgumentException(__('validation.avatar_unavailable'));

            $user->forceFill(['avatar' => $url])->save();
        } catch (Throwable $throwable) {
            Log::warning('Failed to store provider avatar.', [
                'user_id'   => $user->id,
                'exception' => $throwable,
            ]);
        }
    }

    /**
     * Whether the provider vouches that the returned email is verified.
     *
     * Google exposes email_verified in the raw userinfo. GitHub's provider
     * only returns the primary, verified email (Socialite v5.33), so its
     * raw payload carries no flag.
     */
    private function providerVerifiesEmail(string $provider, SocialiteUser $socialUser): bool
    {
        $raw = $socialUser->getRaw();

        $verified = $raw['email_verified'] ?? $raw['verified_email'] ?? null;

        if (is_bool($verified)) {
            return $verified;
        }

        return $provider === 'github';
    }

    /**
     * Reject accounts that may not authenticate.
     *
     * Soft-deleted accounts keep their email and social rows, so they are
     * rejected here without revealing the deletion.
     *
     * @throws ValidationException
     */
    private function ensureCanAuthenticate(User $user): void
    {
        if ($user->trashed()) {
            throw ValidationException::withMessages([
                'email' => [__('auth.failed')],
            ]);
        }

        if ($user->status->allowsAuthentication()) {
            return;
        }

        throw ValidationException::withMessages([
            'email' => [__($user->status->blockedMessageKey())],
        ]);
    }
}
