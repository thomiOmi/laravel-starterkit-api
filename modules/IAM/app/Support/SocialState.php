<?php

declare(strict_types=1);

namespace Modules\IAM\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\EncryptException;
use Illuminate\Support\Facades\Crypt;
use InvalidArgumentException;
use JsonException;

/**
 * Self-contained signed state token for the stateless OAuth flow.
 *
 * The token carries the intended action (login or link) and, for linking,
 * the target user id. It is encrypted with the application key so it cannot
 * be forged or tampered with, and expires after a short window.
 */
final readonly class SocialState
{
    /** Browser cookie that binds a state token to the client that started the flow. */
    public const string COOKIE_NAME = 'social_state';

    /** Minutes a state token stays valid. */
    private const int TTL_MINUTES = 10;

    /**
     * Create a signed state token and bind it to the browser.
     *
     * The token is double-submitted in an HttpOnly cookie, so a callback URL
     * opened in another browser cannot complete the flow (login CSRF).
     *
     * @param array<string, string> $payload The payload to embed.
     *
     * @throws EncryptException When the payload cannot be encrypted.
     * @throws JsonException    When the payload cannot be JSON-encoded.
     */
    public static function create(string $action, array $payload = []): string
    {
        // The payload goes first so it cannot override the action or expiry.
        $state = Crypt::encryptString(json_encode([
            ...$payload,
            'action' => $action,
            'exp'    => now()->addMinutes(self::TTL_MINUTES)->getTimestamp(),
        ], JSON_THROW_ON_ERROR));

        cookie()->queue(cookie(
            name: self::COOKIE_NAME,
            value: $state,
            minutes: self::TTL_MINUTES,
            httpOnly: true,
            sameSite: 'lax',
        ));

        return $state;
    }

    /**
     * Verify a state token against the browser cookie and return its payload.
     *
     * @param string|null $browserState The state cookie sent by the browser.
     *
     * @throws InvalidArgumentException When the token is invalid, expired,
     *                                  or belongs to another browser.
     *
     * @return array{action: string, user_id?: string, exp: int}
     */
    public static function verify(string $state, ?string $browserState): array
    {
        if ($browserState === null || ! hash_equals($state, $browserState)) {
            throw new InvalidArgumentException(__('validation.social_state_invalid'));
        }

        try {
            $payload = json_decode((string) Crypt::decryptString($state), true, 512, JSON_THROW_ON_ERROR);
        } catch (DecryptException|JsonException) {
            throw new InvalidArgumentException(__('validation.social_state_invalid'));
        }

        if (! is_array($payload) || ! isset($payload['action'], $payload['exp'])
            || ! is_string($payload['action']) || ! is_int($payload['exp'])) {
            throw new InvalidArgumentException(__('validation.social_state_invalid'));
        }

        if ($payload['exp'] < now()->getTimestamp()) {
            throw new InvalidArgumentException(__('validation.social_state_expired'));
        }

        $verified = [
            'action' => $payload['action'],
            'exp'    => $payload['exp'],
        ];

        if (is_string($payload['user_id'] ?? null)) {
            $verified['user_id'] = $payload['user_id'];
        }

        return $verified;
    }
}
