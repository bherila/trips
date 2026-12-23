<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ConsentPagePolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_consent_allows_only_the_selected_registered_callback_origin(): void
    {
        $client = $this->registerClient(['https://agent.example.test/callback', 'https://other.example.test/callback']);
        $response = $this->actingAs(User::factory()->create())->get($this->authorizationUrl($client, 'https://agent.example.test/callback'))->assertOk();
        $policy = (string) $response->headers->get('Content-Security-Policy');
        $this->assertMatchesRegularExpression("/form-action 'self' https:\/\/agent\\.example\\.test(?:;|$)/", $policy);
        $this->assertStringNotContainsString('other.example.test', $policy);
        $this->assertStringContainsString("default-src 'self'", $policy);
        $this->assertStringContainsString("frame-ancestors 'none'", $policy);

        // The page's own style is let through by its hash, so it does not show unstyled.
        $style = Str::between((string) $response->getContent(), '<style>', '</style>');
        $this->assertStringContainsString("'sha256-".base64_encode(hash('sha256', $style, true))."'", $policy);

        // The exception is request-local; another page cannot inherit it, even with callback query parameters.
        $ordinary = $this->get('/trips?redirect_uri=https://agent.example.test/callback')->assertOk();
        $this->assertStringNotContainsString('agent.example.test', (string) $ordinary->headers->get('Content-Security-Policy'));
    }

    public function test_an_unregistered_callback_cannot_expand_the_policy(): void
    {
        $client = $this->registerClient(['https://agent.example.test/callback']);
        $response = $this->actingAs(User::factory()->create())->get($this->authorizationUrl($client, 'https://unregistered.example.test/callback'));
        $this->assertNotSame(200, $response->getStatusCode());
        $this->assertStringNotContainsString('unregistered.example.test', (string) $response->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString('agent.example.test', (string) $response->headers->get('Content-Security-Policy'));
    }

    public function test_a_single_registered_loopback_callback_keeps_its_port(): void
    {
        $client = $this->registerClient(['http://127.0.0.1:3210/callback']);
        $response = $this->actingAs(User::factory()->create())->get($this->authorizationUrl($client, null))->assertOk();
        $this->assertStringContainsString("form-action 'self' http://127.0.0.1:3210", (string) $response->headers->get('Content-Security-Policy'));
    }

    public function test_a_validated_native_loopback_callback_may_change_its_port(): void
    {
        $client = $this->registerClient(['http://127.0.0.1:3210/callback']);
        $response = $this->actingAs(User::factory()->create())->get($this->authorizationUrl($client, 'http://127.0.0.1:4567/callback'))->assertOk();
        $this->assertStringContainsString("form-action 'self' http://127.0.0.1:4567", (string) $response->headers->get('Content-Security-Policy'));
        $this->assertStringNotContainsString(':3210', (string) $response->headers->get('Content-Security-Policy'));
    }

    /** @param list<string> $redirects */
    private function registerClient(array $redirects): string
    {
        return (string) $this->postJson('/oauth/register', [
            'client_name' => 'Synthetic consent client',
            'redirect_uris' => $redirects,
            'grant_types' => ['authorization_code', 'refresh_token'],
            'response_types' => ['code'],
            'token_endpoint_auth_method' => 'none',
            'scope' => 'mcp:use trips:read',
        ])->assertCreated()->json('client_id');
    }

    private function authorizationUrl(string $client, ?string $redirect): string
    {
        return '/oauth/authorize?'.http_build_query(array_filter([
            'client_id' => $client,
            'redirect_uri' => $redirect,
            'response_type' => 'code',
            'scope' => 'mcp:use trips:read',
            'resource' => config('bherila-auth.oauth_server.resources.mcp.uri'),
            'state' => 'synthetic-consent-state',
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 64), true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
        ], static fn (mixed $value): bool => $value !== null));
    }
}
