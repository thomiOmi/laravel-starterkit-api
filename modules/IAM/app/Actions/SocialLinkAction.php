<?php

declare(strict_types=1);

namespace Modules\IAM\Actions;

use Illuminate\Contracts\Encryption\EncryptException;
use InvalidArgumentException;
use JsonException;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Modules\IAM\Models\User;
use Modules\IAM\Support\SocialProviders;
use Modules\IAM\Support\SocialState;

final readonly class SocialLinkAction
{
    /** Providers supported by the social flow, shared with the other actions. */
    private const array ALLOWED_PROVIDERS = SocialProviders::ALLOWED;

    /**
     * Build the provider redirect URL that links a new account to the user.
     *
     * @throws InvalidArgumentException When the provider is unsupported or
     *                                  the account is already linked.
     * @throws EncryptException         When the state token cannot be encrypted.
     * @throws JsonException            When the state payload cannot be JSON-encoded.
     */
    public function handle(string $provider, User $user): string
    {
        if (! in_array($provider, self::ALLOWED_PROVIDERS, true)) {
            throw new InvalidArgumentException(__('validation.social_provider_invalid'));
        }

        if ($user->socialAccounts()->where('provider', $provider)->exists()) {
            throw new InvalidArgumentException(__('validation.social_account_exists'));
        }

        $state = SocialState::create('link', ['user_id' => $user->id]);

        /** @var AbstractProvider $driver */
        $driver = Socialite::driver($provider);

        return $driver->stateless()->with(['state' => $state])->redirect()->getTargetUrl();
    }
}
