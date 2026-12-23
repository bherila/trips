<?php

namespace App\Support;

use BWH\Auth\OAuth\OAuthClient;

final class SignIn
{
    /**
     * Whether this application has a client at the identity provider: a client id, a
     * provider URL, and the stable provider name accounts are bound under.
     */
    public static function available(): bool
    {
        $provider = config('bherila-auth.oauth_client.provider');

        return is_string($provider) && $provider !== '' && OAuthClient::isConfigured();
    }
}
