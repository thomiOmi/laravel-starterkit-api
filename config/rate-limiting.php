<?php

declare(strict_types=1);

use App\Support\RateLimit;

return [

    /*
    |--------------------------------------------------------------------------
    | API Rate Limiting
    |--------------------------------------------------------------------------
    |
    | Default rate limit for all API routes. This applies to general API
    | endpoints that do not have their own specific rate limiters.
    |
    | Values stay raw: App\Support\RateLimit validates them when a limiter
    | runs and falls back to the default below when the value is not a
    | positive integer. security:check reports invalid values.
    |
    */

    'api' => [
        'limit' => env('RATE_LIMIT_API', RateLimit::API),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authentication Rate Limiting
    |--------------------------------------------------------------------------
    |
    | Rate limits for authentication-related endpoints such as login,
    | registration, password reset, etc. Limits are applied per email
    | address and per IP address to prevent brute force attacks.
    |
    */

    'auth' => [
        'limit_per_email' => env('RATE_LIMIT_AUTH_PER_EMAIL', RateLimit::AUTH_PER_EMAIL),
        'limit_per_ip'    => env('RATE_LIMIT_AUTH_PER_IP', RateLimit::AUTH_PER_IP),
    ],

    /*
    |--------------------------------------------------------------------------
    | Authenticated User Rate Limiting
    |--------------------------------------------------------------------------
    |
    | Rate limit for endpoints that require an authenticated user. This
    | applies to protected API routes that are accessed with a valid
    | Bearer token or SPA session.
    |
    */

    'authenticated' => [
        'limit' => env('RATE_LIMIT_AUTHENTICATED', RateLimit::AUTHENTICATED),
    ],

    /*
    |--------------------------------------------------------------------------
    | Media Rate Limiting
    |--------------------------------------------------------------------------
    |
    | Uploads and on-demand image modifiers cost far more per request than
    | a typical API call (storage writes, image decoding), so they get
    | stricter per-user limiters on top of the general api limiter.
    |
    */

    'media_upload' => [
        'limit' => env('RATE_LIMIT_MEDIA_UPLOAD', RateLimit::MEDIA_UPLOAD),
    ],

    'media_modifier' => [
        'limit' => env('RATE_LIMIT_MEDIA_MODIFIER', RateLimit::MEDIA_MODIFIER),
    ],
];
