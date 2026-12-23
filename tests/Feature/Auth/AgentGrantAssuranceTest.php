<?php

declare(strict_types=1);

namespace Tests\Feature\Auth;

use BWH\Auth\OAuth\AuthenticationRequirement as Assurance;
use BWH\Auth\OAuth\Session\AuthenticationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

final class AgentGrantAssuranceTest extends TestCase
{
    use RefreshDatabase;

    private const CALLBACK = 'https://agent.example.test/callback';

    /** @return iterable<string, array{string|null, list<string>, bool}> */
    public static function signIns(): iterable
    {
        yield 'password' => [Assurance::ACR_SINGLE, ['pwd'], true];
        yield 'passkey' => [Assurance::ACR_SINGLE, ['swk'], true];
        yield 'verified passkey' => [Assurance::ACR_PHISHING_RESISTANT, ['hwk'], true];
        yield 'federated' => [Assurance::ACR_SINGLE, ['fed'], true];
        yield 'password and code' => [Assurance::ACR_MFA, ['pwd', 'otp'], true];
        yield 'provider MFA' => [Assurance::ACR_MFA, ['pwd', 'otp', 'mfa'], true];
        yield 'incomplete MFA' => [Assurance::ACR_MFA, ['pwd'], false];
        yield 'password labelled as passkey' => [Assurance::ACR_PHISHING_RESISTANT, ['pwd'], false];
        yield 'mixed single' => [Assurance::ACR_SINGLE, ['pwd', 'otp'], false];
        yield 'email recovery' => [Assurance::ACR_SINGLE, ['otp'], false];
        yield 'absent method' => [Assurance::ACR_SINGLE, [], false];
        yield 'absent level' => [null, ['pwd'], false];
        yield 'unknown level' => ['other', ['pwd'], false];
        yield 'unknown method' => [Assurance::ACR_SINGLE, ['other'], false];
    }

    /** @param list<string> $methods */
    #[DataProvider('signIns')]
    public function test_agent_approval_checks_the_provider_sign_in(?string $level, array $methods, bool $allowed): void
    {
        $this->signIn($level, $methods);
        [$url] = $this->authorization('mcp');
        $this->get($url)->assertOk();
        $approval = $this->post('/oauth/authorize', ['auth_token' => session('authToken')]);
        if ($allowed) {
            $approval->assertRedirect();
            $this->assertDatabaseCount('oauth_auth_codes', 1);
        } else {
            $approval->assertUnauthorized()->assertJsonPath('error', 'access_denied');
            $this->assertDatabaseCount('oauth_auth_codes', 0);
            $this->assertAuthenticated();
        }
    }

    public function test_rest_approval_rechecks_the_session_after_the_consent_page_was_rendered(): void
    {
        $this->signIn(Assurance::ACR_SINGLE, ['fed']);
        [$url] = $this->authorization('rest');
        $this->get($url)->assertOk();
        $token = session('authToken');
        session()->forget(AuthenticationContext::SESSION_KEY);
        $this->post('/oauth/authorize', ['auth_token' => $token, 'amr' => ['fed'], 'acr' => Assurance::ACR_SINGLE])
            ->assertUnauthorized()->assertJsonPath('error', 'access_denied');
        $this->assertDatabaseCount('oauth_auth_codes', 0);
    }

    public function test_consent_cannot_be_approved_using_another_accounts_context(): void
    {
        $this->signIn(Assurance::ACR_SINGLE, ['pwd']);
        [$url] = $this->authorization('mcp');
        $this->get($url)->assertOk();
        session()->put(AuthenticationContext::SESSION_KEY.'.account', 'another-account');
        $this->post('/oauth/authorize', ['auth_token' => session('authToken')])
            ->assertUnauthorized()->assertJsonPath('error', 'access_denied');
        $this->assertDatabaseCount('oauth_auth_codes', 0);
    }

    public function test_a_previous_grant_cannot_skip_the_check_and_can_still_refresh(): void
    {
        $this->signIn(Assurance::ACR_SINGLE, ['pwd']);
        [$url, $client] = $this->authorization('mcp');
        $this->get($url)->assertOk();
        $response = $this->post('/oauth/authorize', ['auth_token' => session('authToken')])->assertRedirect();
        parse_str((string) parse_url((string) $response->headers->get('Location'), PHP_URL_QUERY), $query);
        $base = ['client_id' => $client, 'resource' => config('bherila-auth.oauth_server.resources.mcp.uri')];
        $tokens = $this->postJson('/oauth/token', [
            ...$base, 'grant_type' => 'authorization_code', 'redirect_uri' => self::CALLBACK,
            'code' => $query['code'], 'code_verifier' => str_repeat('v', 64),
        ])->assertOk();

        // Passport now has a live token covering every requested scope and approves on GET.
        $this->get($url)->assertRedirect();
        $this->assertDatabaseCount('oauth_auth_codes', 2);
        session()->put(AuthenticationContext::SESSION_KEY.'.amr', ['otp']);
        $this->get($url)->assertUnauthorized()->assertJsonPath('error', 'access_denied');
        $this->assertDatabaseCount('oauth_auth_codes', 2);
        $this->postJson('/oauth/token', [
            ...$base, 'grant_type' => 'refresh_token', 'refresh_token' => $tokens->json('refresh_token'),
        ])->assertOk();
    }

    /** @param list<string> $methods */
    private function signIn(?string $level, array $methods): void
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
                'auth_time' => now()->getTimestamp(), 'amr' => $methods, 'acr' => $level,
            ]),
        ]);
        $this->get('/oauth/redirect')->assertRedirect();
        $this->get('/oauth/callback?'.http_build_query(['state' => session('oauth.login.state'), 'code' => 'synthetic']))->assertRedirect('/');
        $this->assertAuthenticated();
    }

    /** @return array{string, string} */
    private function authorization(string $target): array
    {
        $scope = $target === 'mcp' ? 'mcp:use trips:read' : 'trips:read';
        $client = (string) $this->postJson('/oauth/register', [
            'client_name' => 'Example client', 'redirect_uris' => [self::CALLBACK],
            'grant_types' => ['authorization_code', 'refresh_token'], 'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none', 'scope' => $scope,
        ])->assertCreated()->json('client_id');

        return ['/oauth/authorize?'.http_build_query([
            'client_id' => $client, 'redirect_uri' => self::CALLBACK, 'response_type' => 'code', 'scope' => $scope,
            'resource' => config("bherila-auth.oauth_server.resources.{$target}.uri"), 'state' => 'synthetic',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 64), true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ]), $client];
    }
}
