<?php

namespace App\Support;

use App\Models\User;
use BWH\Auth\OAuth\Credentials\CredentialOwnerPolicy;
use Illuminate\Contracts\Auth\Authenticatable;

/**
 * Whether an account may hold OAuth credentials (authorization codes, access and refresh
 * tokens). The package's default only knows `is_disabled`; this template disables accounts
 * with `disabled_at`, so it answers from the same rule as sign-in. Keep the two in step by
 * deciding in User::canLogin(). When an account is disabled, also call
 * OAuthCredentialOwners::revokeAll($user) so re-enabling it does not revive old credentials.
 */
final class UserCredentialOwnerPolicy implements CredentialOwnerPolicy
{
    public function mayHoldCredentials(Authenticatable $owner): bool
    {
        return $owner instanceof User && $owner->canLogin();
    }
}
