<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Parse and validate the per-minute rate limits read from the environment.
 *
 * The raw environment value reaches the configuration unchanged, so both the
 * limiters and the production security check can tell a valid limit from a
 * mistyped one instead of silently treating it as zero.
 */
final class RateLimit
{
    public const int API = 60;

    public const int AUTH_PER_EMAIL = 5;

    public const int AUTH_PER_IP = 10;

    public const int AUTHENTICATED = 120;

    public const int MEDIA_UPLOAD = 10;

    public const int MEDIA_MODIFIER = 30;

    public const int PASSWORD_CONFIRM = 5;

    /**
     * Parse a configured limit into a positive integer.
     *
     * Returns null for anything that is not a positive integer: null,
     * booleans, arrays, empty strings, zero, negative numbers, decimals and
     * non-numeric text.
     */
    public static function parse(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value >= 1 ? $value : null;
        }

        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if ($value === '' || preg_match('/^\d+$/', $value) !== 1) {
            return null;
        }

        $parsed = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return is_int($parsed) ? $parsed : null;
    }

    /**
     * Resolve a configured limit, falling back to the given default.
     */
    public static function resolve(mixed $value, int $default): int
    {
        return self::parse($value) ?? $default;
    }
}
