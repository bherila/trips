<?php

namespace Tests\Feature\Api;

use App\Models\User;
use BWH\Auth\OAuth\AuthenticationRequirement;
use BWH\Auth\Testing\AssertsAgentOAuthContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Connecting an AI app for real: it registers itself, a person approves it, and it gets its own token. */
final class AiSignInTest extends TestCase
{
    use AssertsAgentOAuthContract;
    use RefreshDatabase;

    public function test_each_endpoint_says_where_to_get_a_token_for_it(): void
    {
        $this->assertAgentOAuthDiscovery();
        $this->assertProtectedResourceChallenge('POST', '/api/v1/mcp', 'http://localhost/api/v1/mcp');
        $this->assertProtectedResourceChallenge('GET', '/api/v1/trips', 'http://localhost/api/v1');
    }

    public function test_a_token_for_rest_does_not_open_mcp(): void
    {
        $token = $this->assertAgentOAuthLifecycle($this->signedIn(), 'trips:read', '/api/v1/trips')['access_token'];
        $this->app['auth']->forgetGuards();
        $this->agentOAuthProbe('POST', '/api/v1/mcp', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
    }

    public function test_a_token_for_mcp_does_not_open_rest(): void
    {
        $token = $this->assertOmittedResourceConnection($this->signedIn(), 'mcp:use trips:read', 'POST', '/api/v1/mcp')['access_token'];
        $this->app['auth']->forgetGuards();
        $this->agentOAuthProbe('GET', '/api/v1/trips', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
    }

    public function test_a_renewal_token_used_twice_ends_the_connection(): void
    {
        $this->assertRefreshTokenReuseRevokesGrant($this->signedIn(), 'mcp:use trips:read', 'POST', '/api/v1/mcp');
    }

    public function test_a_disabled_account_loses_its_connections(): void
    {
        $user = $this->signedIn();
        $token = $this->assertOmittedResourceConnection($user, 'mcp:use trips:read', 'POST', '/api/v1/mcp')['access_token'];
        $user->forceFill(['disabled_at' => now()])->save();
        $this->app['auth']->forgetGuards();
        $this->agentOAuthProbe('POST', '/api/v1/mcp', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
    }

    public function test_settings_shows_the_address_and_disconnects_every_app(): void
    {
        $user = $this->signedIn();
        $this->get('/settings')->assertOk()->assertSee('http://localhost/api/v1/mcp')->assertDontSee('disconnect-apps');
        $token = $this->assertOmittedResourceConnection($user, 'mcp:use trips:read', 'POST', '/api/v1/mcp')['access_token'];

        $this->actingAs($user, 'web')->get('/settings')->assertSee('Omitted-resource contract client')->assertSee('disconnect-apps');
        $this->actingAs($user, 'web')->deleteJson('/connected-apps')->assertNoContent();
        $this->get('/settings')->assertDontSee('disconnect-apps');
        $this->app['auth']->forgetGuards();
        $this->agentOAuthProbe('POST', '/api/v1/mcp', ['Authorization' => 'Bearer '.$token])->assertUnauthorized();
    }

    /** Approving an app needs a sign-in at the identity provider, not only a session. */
    private function signedIn(): User
    {
        config([
            'bherila-auth.oauth_client.provider' => 'example-id',
            'bherila-auth.oauth_client.base_url' => 'https://id.example.test',
            'bherila-auth.oauth_client.client_id' => 'trips',
            'bherila-auth.oauth_client.client_secret' => 'synthetic',
            'bherila-auth.oauth_client.redirect_uri' => 'http://localhost/oauth/callback',
        ]);
        Http::fake([
            'https://id.example.test/oauth/token' => Http::response(['access_token' => 'synthetic', 'token_type' => 'Bearer']),
            'https://id.example.test/api/oauth/user' => Http::response([
                'sub' => 'person', 'name' => 'Example Person', 'email' => 'person@example.test', 'email_verified' => true,
                'auth_time' => now()->getTimestamp(), 'amr' => ['pwd'], 'acr' => AuthenticationRequirement::ACR_SINGLE,
            ]),
            '*' => Http::response([], 503),
        ]);
        $this->get('/oauth/redirect')->assertRedirect();
        $this->get('/oauth/callback?'.http_build_query(['state' => session('oauth.login.state'), 'code' => 'synthetic']))->assertRedirect('/');

        return User::query()->where('email', 'person@example.test')->firstOrFail();
    }
}
