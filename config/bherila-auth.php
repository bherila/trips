<?php

/*
 * Only the keys this application overrides; bherila/auth-laravel merges the rest from its
 * own config/bherila-auth.php (vendor/bherila/auth-laravel/config/bherila-auth.php).
 */
return [
    // People sign in at the identity provider, so the package's local credential routes
    // (password reset and change, passkeys, two-factor, password confirmation) stay off.
    'routes' => [
        'enabled' => false,
        'passkeys' => false,
        'password_resets' => false,
        'change_password' => false,
        'confirm_password' => false,
        'two_factor' => false,
    ],

    'oauth_client' => [
        // No defaults: the package's would point at a real provider. SignIn::available()
        // is false, and the sign-in routes 404, until both are set.
        'provider' => env('OAUTH_PROVIDER', ''),
        'base_url' => env('OAUTH_PROVIDER_URL', ''),
    ],

    'oauth_login' => [
        // Only an address the provider has proven signs in. Invitations are applied by
        // address, so an unproven one could claim someone else's invitation.
        'require_verified_email' => (bool) env('BHERILA_AUTH_OAUTH_REQUIRE_VERIFIED_EMAIL', true),
    ],
];
