<?php

declare(strict_types=1);

return [

    /*
    |--------------------------------------------------------------------------
    | IAM Authentication Language Lines
    |--------------------------------------------------------------------------
    |
    | Loaded under the module namespace, so call these keys as
    | __('iam::auth.<key>'). Keys used by app/ or the framework live in the
    | root lang/ directory instead.
    |
    */

    // Auth flow
    'register_success'             => 'Registration successful.',
    'login_success'                => 'Login successful.',
    'logout_success'               => 'Logout successful.',
    'password_invalid'             => 'The provided password does not match your current password.',
    'password_reset_link_sent'     => 'We have emailed your password reset link.',
    'password_reset_success'       => 'Your password has been reset.',
    'password_updated'             => 'Your password has been updated.',
    'password_expired'             => 'Your password has expired. Please update your password.',
    'profile_updated'              => 'Your profile has been updated.',
    'device_logout_success'        => 'Device logged out successfully.',
    'other_devices_logout_success' => 'Other devices logged out successfully.',
    'social_login_success'         => 'Social login successful.',
    'social_link_success'          => 'Social account linked successfully.',
    'social_unlink_success'        => 'Social account unlinked successfully.',
    'social_unlink_blocked'        => 'You cannot unlink your last sign-in method without a password.',
    'social_email_unverified'      => 'This email already belongs to an account. Log in and link the provider from your profile.',
    'social_redirect_ready'        => 'Social authentication URL generated.',
    'social_denied'                => 'You have denied the authorization request.',
    'email_change_verify'          => 'Email changed. Please verify your new address.',
    'email_verified'               => 'Email verified successfully.',
    'email_verification_sent'      => 'A new verification link has been sent to your email address.',
    'email_not_verified'           => 'Email Not Verified',

];
