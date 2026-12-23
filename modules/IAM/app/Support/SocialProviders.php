<?php

declare(strict_types=1);

namespace Modules\IAM\Support;

/**
 * Providers supported by the social authentication flow.
 */
final class SocialProviders
{
    /** @var array<int, string> */
    public const array ALLOWED = ['google', 'github'];
}
