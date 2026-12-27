<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use BWH\Auth\OAuth\Impersonation\ImpersonationContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Sign-in through the identity provider, against a faked provider. The account rules are the
 * package's (SubjectBoundAccounts); these tests pin the ones this template relies on.
 */
final class OAuthSignInTest extends TestCase
{
    use RefreshDatabase;

    private const PROVIDER = 'example-id';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'bherila-auth.oauth_client.provider' => self::PROVIDER,
            'bherila-auth.oauth_client.base_url' => 'https://id.example.test',
            'bherila-auth.oauth_client.client_id' => 'template-client',
            'bherila-auth.oauth_client.client_secret' => 'template-secret',
            'bherila-auth.oauth_client.redirect_uri' => 'http://localhost/oauth/callback',
        ]);
    }

    public function test_the_sign_in_routes_do_not_exist_without_a_provider_client(): void
    {
        config(['bherila-auth.oauth_client.client_id' => null]);

        $this->get('/login')->assertNotFound();
        $this->get('/oauth/redirect')->assertNotFound();
        $this->get('/oauth/callback?state=s&code=c')->assertNotFound();
        Http::assertNothingSent();
    }

    public function test_a_provider_without_a_stable_name_is_not_a_configured_client(): void
    {
        config(['bherila-auth.oauth_client.provider' => '']);

        $this->get('/oauth/redirect')->assertNotFound();
    }

    public function test_the_login_page_offers_the_provider_and_keeps_the_return_path(): void
    {
        $this->withoutVite();

        $this->get('/login?redirect=/lists/7')
            ->assertOk()
            ->assertSee(route('oauth.redirect', ['redirect' => '/lists/7']), false);
    }

    public function test_switching_accounts_ends_the_provider_session_and_keeps_the_trip_path_local(): void
    {
        $destination = '/trips/example?part=2';
        $endSession = 'https://id.example.test/oauth/end-session?'.http_build_query([
            'client_id' => 'template-client',
            'post_logout_redirect_uri' => route('oauth.redirect'),
        ]);

        $this->get('/login?'.http_build_query(['redirect' => $destination]))
            ->assertOk()
            ->assertSeeText('Use another account')
            ->assertSee('href="'.e($endSession).'"', false)
            ->assertSee('rel="nofollow noreferrer"', false)
            ->assertSessionHas('url.intended', url($destination));

        // The provider returns to the ordinary sign-in start without the private path.
        $this->get('/oauth/redirect')->assertRedirect()->assertSessionHas('oauth.login.state');
        $this->fakeProvider('other-subject', 'Other Person', 'other@example.test');
        $this->returnFromProvider()->assertRedirect($destination);
    }

    public function test_switching_accounts_does_not_remember_an_external_destination(): void
    {
        $this->get('/login?redirect=https://elsewhere.example.test/')
            ->assertOk()
            ->assertSeeText('Use another account')
            ->assertSessionMissing('url.intended');
    }

    public function test_sign_in_starts_an_authorization_code_flow_with_pkce(): void
    {
        $location = (string) $this->get('/oauth/redirect')->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith('https://id.example.test/oauth/authorize?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('code', $query['response_type'] ?? null);
        $this->assertSame('S256', $query['code_challenge_method'] ?? null);
        $this->assertSame('template-client', $query['client_id'] ?? null);
        $this->assertSame(session('oauth.login.state'), $query['state'] ?? null);
    }

    public function test_first_sign_in_creates_an_account_bound_by_subject(): void
    {
        $this->fakeProvider('subject-1', 'New Person', 'new@example.test');

        $this->returnFromProvider()->assertRedirect('/');

        $user = User::query()->where('oauth_provider', self::PROVIDER)->where('oauth_subject', 'subject-1')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertSame('new@example.test', $user->email);
    }

    public function test_a_returning_person_is_found_by_subject_even_after_changing_address(): void
    {
        $user = User::factory()->create(['email' => 'old@example.test']);
        $user->forceFill(['oauth_provider' => self::PROVIDER, 'oauth_subject' => 'subject-2'])->save();
        $this->fakeProvider('subject-2', 'Same Person', 'renamed@example.test');

        $this->returnFromProvider()->assertRedirect('/');

        $this->assertAuthenticatedAs($user);
        $this->assertSame('renamed@example.test', $user->fresh()?->email);
        $this->assertSame(1, User::query()->count());
    }

    public function test_an_address_never_adopts_an_unbound_account(): void
    {
        $existing = User::factory()->create(['email' => 'holder@example.test']);
        $this->fakeProvider('stranger-subject', 'Someone Else', 'holder@example.test');

        // Another account already holds the address: refused, with nothing linked or created.
        $this->returnFromProvider()->assertStatus(409);

        $this->assertGuest();
        $this->assertNull($existing->fresh()?->oauth_subject);
        $this->assertSame(1, User::query()->count());
    }

    public function test_a_bound_account_whose_address_collides_with_another_is_refused(): void
    {
        $bound = User::factory()->create(['email' => 'mine@example.test']);
        $bound->forceFill(['oauth_provider' => self::PROVIDER, 'oauth_subject' => 'subject-3'])->save();
        $other = User::factory()->create(['email' => 'taken@example.test']);
        $this->fakeProvider('subject-3', 'Mover', 'taken@example.test');

        $this->returnFromProvider()->assertStatus(409);

        $this->assertGuest();
        $this->assertSame('mine@example.test', $bound->fresh()?->email);
        $this->assertSame('taken@example.test', $other->fresh()?->email);
    }

    public function test_a_disabled_account_cannot_sign_in(): void
    {
        $user = User::factory()->create(['email' => 'disabled@example.test']);
        $user->forceFill([
            'oauth_provider' => self::PROVIDER,
            'oauth_subject' => 'subject-4',
            'disabled_at' => now(),
        ])->save();
        $this->fakeProvider('subject-4', 'Disabled Person', 'disabled@example.test');

        $this->returnFromProvider()->assertForbidden();

        $this->assertGuest();
    }

    public function test_an_address_the_provider_has_not_proven_cannot_sign_in(): void
    {
        $this->fakeProvider('subject-5', 'Unproven', 'unproven@example.test', verified: null);

        $this->returnFromProvider()->assertForbidden();

        $this->assertGuest();
        $this->assertSame(0, User::query()->count());
    }

    public function test_signing_out_ends_the_session_at_the_provider(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['oauth_provider' => self::PROVIDER, 'oauth_subject' => 'subject-6'])->save();

        $location = (string) $this->actingAs($user)->post('/logout', [], ['Accept' => 'application/json'])->assertRedirect()->headers->get('Location');

        $this->assertStringStartsWith('https://id.example.test/oauth/end-session?', $location);
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        $this->assertSame('template-client', $query['client_id'] ?? null);
        $this->assertGuest();
    }

    public function test_the_installed_app_can_wait_for_local_logout_before_clearing_its_copies(): void
    {
        $answer = $this->actingAs(User::factory()->create())
            ->postJson('/logout?redirect=https://elsewhere.example.test/', [], ['X-Trips-Sign-Out' => '1'])
            ->assertOk()
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('signedOut', true)
            ->assertDontSee('elsewhere.example.test');
        $this->assertGuest();
        self::assertStringStartsWith('https://id.example.test/oauth/end-session?', $answer->json('next'));
    }

    public function test_browser_logout_finishes_the_form_before_navigating_to_the_provider(): void
    {
        $user = User::factory()->create();
        $endSession = 'https://id.example.test/oauth/end-session?'.http_build_query([
            'client_id' => 'template-client',
            'post_logout_redirect_uri' => url('/'),
        ]);

        $this->actingAs($user);
        $policy = (string) $this->get('/trips')->assertOk()->headers->get('Content-Security-Policy');
        $this->assertMatchesRegularExpression("/form-action 'self'(?:;|$)/", $policy);

        $this->post('/logout?redirect=https://elsewhere.example.test/', [], ['Accept' => 'text/html,application/xhtml+xml,*/*;q=0.8'])
            ->assertOk()
            ->assertViewIs('bherila-auth::signing-out')
            ->assertHeaderMissing('Location')
            ->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('Referrer-Policy', 'no-referrer')
            ->assertSee('<meta http-equiv="refresh" content="0;url='.e($endSession).'">', false)
            ->assertSee('href="'.e($endSession).'"', false)
            ->assertSeeText('Continue signing out')
            ->assertDontSee('elsewhere.example.test');
        $this->assertGuest();
    }

    public function test_browser_logout_without_a_provider_still_redirects_home(): void
    {
        config(['bherila-auth.oauth_client.client_id' => null]);

        $this->actingAs(User::factory()->create())->post('/logout', [], ['Accept' => 'text/html'])->assertRedirect('/');
        $this->assertGuest();
    }

    public function test_stopping_impersonation_keeps_the_actor_signed_in_at_the_provider(): void
    {
        config(['bherila-auth.impersonation.enabled' => true]);
        $user = User::factory()->create();
        $exit = 'https://id.example.test/oauth/end-session?client_id=template-client&impersonation=view-as-id';
        $this->actingAs($user)->withSession([ImpersonationContext::SESSION_KEY => [
            'user' => (string) $user->getKey(),
            'subject' => 'target',
            'actor_subject' => 'operator',
            'actor_name' => 'Test Operator',
            'id' => 'view-as-id',
            'expires_at' => now()->addMinutes(5)->timestamp,
            'reason' => 'Test',
            'checked_at' => now()->timestamp,
        ]])->post('/logout', [], ['Accept' => 'text/html'])
            ->assertOk()->assertHeaderMissing('Location')
            ->assertSee('content="0;url='.e($exit).'"', false)
            ->assertSee('href="'.e($exit).'"', false)
            ->assertSeeText('Stop viewing as')
            ->assertDontSee('post_logout_redirect_uri');
        $this->assertGuest();
    }

    public function test_wildcard_accept_keeps_the_provider_redirect(): void
    {
        $this->actingAs(User::factory()->create())->post('/logout', [], ['Accept' => '*/*'])
            ->assertRedirectContains('https://id.example.test/oauth/end-session?');
        $this->assertGuest();
    }

    public function test_signing_out_without_a_provider_client_stays_local(): void
    {
        config(['bherila-auth.oauth_client.client_id' => null]);
        $user = User::factory()->create();

        $this->actingAs($user)->post('/logout')->assertRedirect('/');

        $this->assertGuest();
    }

    /**
     * @return TestResponse<Response>
     */
    private function returnFromProvider(): TestResponse
    {
        return $this->withSession([
            'oauth.login.state' => 'expected-state',
            'oauth.login.code_verifier' => str_repeat('v', 64),
        ])->get('/oauth/callback?state=expected-state&code=authorization-code');
    }

    private function fakeProvider(string $subject, string $name, string $email, ?bool $verified = true): void
    {
        Http::fake(function (Request $request) use ($subject, $name, $email, $verified) {
            if ($request->url() === 'https://id.example.test/oauth/token') {
                $this->assertSame('authorization_code', $request['grant_type']);
                $this->assertSame(str_repeat('v', 64), $request['code_verifier']);

                return Http::response(['access_token' => 'test-access-token', 'token_type' => 'Bearer'], 200);
            }

            if ($request->url() === 'https://id.example.test/api/oauth/user') {
                $identity = ['sub' => $subject, 'name' => $name, 'email' => $email];
                if ($verified !== null) {
                    $identity['email_verified'] = $verified;
                }

                return Http::response($identity, 200);
            }

            return Http::response([], 404);
        });
    }
}
