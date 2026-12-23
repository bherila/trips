<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use BWH\Auth\OAuth\Credentials\CredentialOwnerPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * OAuth credentials follow the same account rule as sign-in (User::canLogin()), including
 * `disabled_at`, which the package's default policy does not know about.
 */
final class CredentialOwnerPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_enabled_account_may_hold_credentials(): void
    {
        $user = User::factory()->create();

        $this->assertTrue(app(CredentialOwnerPolicy::class)->mayHoldCredentials($user));
    }

    public function test_a_disabled_account_may_not_hold_credentials(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['disabled_at' => now()])->save();

        $this->assertFalse(app(CredentialOwnerPolicy::class)->mayHoldCredentials($user));
    }
}
