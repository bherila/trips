<?php

namespace Tests\Feature\Trips;

use App\Domain\Access\Role;
use App\Domain\Mail\EmailStatus;
use App\Models\AiKey;
use App\Models\ForwardedEmail;
use App\Models\SharedAiKey;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** The AI key an administrator provides, and each person's daily limit on it. */
final class SharedAiKeyTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    private const INPUT = ['provider' => 'anthropic', 'key' => 'site-key-0123456789abcdef', 'daily_limit_cents' => 25];

    private User $admin;

    private User $mary;

    private Trip $trip;

    protected function setUp(): void
    {
        parent::setUp();
        foreach (['provider' => 'test', 'base_url' => 'https://identity.example.test', 'client_id' => 'client', 'client_secret' => 'synthetic'] as $key => $value) {
            config(['bherila-auth.oauth_client.'.$key => $value]);
        }
        $this->admin = $this->person('Admin');
        $this->mary = $this->person('Mary');
        $this->trip = $this->trip($this->mary);
        Http::preventStrayRequests();
        Http::fake([
            'https://identity.example.test/api/reconciliation/identity-status' => fn (Request $request) => Http::response([
                'contract_version' => 1, 'active' => true, 'subject' => $request['subject'], 'credential_version' => 0, 'recovery_epoch' => 1,
                'provider_administrator' => $request['subject'] === $this->admin->oauth_subject,
            ]),
            // At this app's price, 10,000 tokens in and 1,000 out cost $0.0015.
            'api.anthropic.com/*' => Http::response([
                'id' => 'msg', 'type' => 'message', 'role' => 'assistant', 'stop_reason' => 'tool_use',
                'content' => [['type' => 'tool_use', 'id' => 't', 'name' => 'report_bookings', 'input' => ['bookings' => []]]],
                'usage' => ['input_tokens' => 10_000, 'output_tokens' => 1_000],
            ]),
        ]);
    }

    private function shareKey(): void
    {
        SharedAiKey::query()->create(['id' => SharedAiKey::ID] + self::INPUT);
    }

    private function spent(User $user, int $micros): void
    {
        DB::table('ai_spend')->insert(['user_id' => $user->id, 'day' => now('UTC')->format('Y-m-d'), 'cost_micros' => $micros]);
    }

    /** Someone approves an email that was waiting, so it is read with the key they may use. */
    private function read(User $user): ForwardedEmail
    {
        $email = ForwardedEmail::query()->create([
            'trip_id' => $this->trip->id, 'source_key' => hash('sha256', uniqid('', true)), 'from_address' => 'airline@example.test', 'subject' => 'Your flight',
            'status' => EmailStatus::Held, 'content' => ['text' => 'United 1234', 'sent_at' => null, 'attachments' => []],
        ]);
        $this->actingAs($user)->postJson("/emails/{$email->id}/read")->assertOk();

        return $email->refresh();
    }

    public function test_only_an_administrator_sees_or_changes_it(): void
    {
        $this->shareKey();
        $this->actingAs($this->mary)->get('/settings')->assertOk()->assertDontSee('AI key for everyone')->assertDontSee('daily_limit_cents');
        $this->putJson('/shared-ai-key', ['daily_limit_cents' => 9_999] + self::INPUT)->assertForbidden();
        $this->deleteJson('/shared-ai-key')->assertForbidden();
        self::assertSame(25, SharedAiKey::current()?->daily_limit_cents);
        // Being one gives no access to anyone's trip.
        $this->actingAs($this->admin)->get("/trips/{$this->trip->id}")->assertNotFound();
    }

    public function test_nobody_is_an_administrator_when_the_provider_does_not_say_so(): void
    {
        config(['bherila-auth.oauth_client.base_url' => 'https://down.example.test']);
        $this->actingAs($this->admin)->get('/settings')->assertOk()->assertDontSee('AI key for everyone');
        $this->putJson('/shared-ai-key', self::INPUT)->assertForbidden();
        self::assertNull(SharedAiKey::current());
    }

    public function test_an_administrator_saves_changes_and_removes_it(): void
    {
        $this->actingAs($this->admin)->putJson('/shared-ai-key', self::INPUT)->assertOk();
        self::assertStringNotContainsString('site-key', (string) DB::table('shared_ai_key')->value('key'));
        $this->get('/settings')->assertOk()->assertSee('up to $0.25 a day')->assertDontSee('site-key');

        // A new limit keeps the key; another service needs its own.
        $this->putJson('/shared-ai-key', ['key' => null, 'daily_limit_cents' => 150] + self::INPUT)->assertOk();
        self::assertSame(['site-key-0123456789abcdef', 150], [SharedAiKey::current()?->key, SharedAiKey::current()?->daily_limit_cents]);
        $this->putJson('/shared-ai-key', ['provider' => 'gemini', 'key' => null] + self::INPUT)->assertJsonValidationErrorFor('key');
        $this->putJson('/shared-ai-key', ['daily_limit_cents' => 0] + self::INPUT)->assertJsonValidationErrorFor('daily_limit_cents');

        $this->deleteJson('/shared-ai-key')->assertNoContent();
        self::assertNull(SharedAiKey::current());
    }

    public function test_someone_without_a_key_uses_it_until_their_daily_limit(): void
    {
        $this->shareKey();
        $this->spent($this->mary, 249_000);
        self::assertSame(EmailStatus::Nothing, $this->read($this->mary)->status);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('x-api-key', 'site-key-0123456789abcdef'));
        self::assertSame(250_500, (int) DB::table('ai_spend')->value('cost_micros'));

        $refused = $this->read($this->mary);
        self::assertSame(EmailStatus::Failed, $refused->status);
        self::assertStringContainsString("Mary has used today's allowance", (string) $refused->note);
        $this->get('/settings')->assertOk()->assertSee('You have used today’s allowance of this site’s key ($0.25)');

        // The limit is each person's, and starts again the next day.
        $john = $this->person('John');
        $this->share($this->trip, $john, Role::Editor);
        self::assertSame(EmailStatus::Nothing, $this->read($john)->status);
        $this->travel(1)->days();
        self::assertSame(EmailStatus::Nothing, $this->read($this->mary)->status);
    }

    public function test_a_persons_own_key_comes_first_and_has_no_limit(): void
    {
        $this->shareKey();
        $this->spent($this->mary, 250_000);
        AiKey::query()->create(['user_id' => $this->mary->id, 'provider' => 'anthropic', 'key' => 'marys-key-0123456789']);
        self::assertSame(EmailStatus::Nothing, $this->read($this->mary)->status);
        Http::assertSent(fn (Request $request): bool => $request->hasHeader('x-api-key', 'marys-key-0123456789'));
        self::assertSame(250_000, (int) DB::table('ai_spend')->value('cost_micros'));
    }

    public function test_it_is_not_used_for_a_model_without_a_price(): void
    {
        $this->shareKey();
        config(['genai.providers.anthropic.model' => 'claude-something-new']);
        self::assertSame(EmailStatus::Failed, $this->read($this->mary)->status);
        Http::assertNothingSent();
        $this->actingAs($this->admin)->putJson('/shared-ai-key', self::INPUT)->assertJsonValidationErrorFor('provider');
    }

    public function test_every_service_a_person_can_choose_has_a_price(): void
    {
        foreach (['anthropic', 'gemini', 'meta'] as $provider) {
            $this->actingAs($this->admin)->putJson('/shared-ai-key', ['provider' => $provider] + self::INPUT)->assertOk();
        }
    }

    public function test_people_see_what_they_have_used(): void
    {
        $this->shareKey();
        $this->spent($this->mary, 40_000);
        $this->actingAs($this->mary)->get('/settings')->assertOk()->assertSee('up to $0.25 a day. You have used $0.04 today.');
        $this->actingAs($this->admin)->get('/settings')->assertOk()->assertSee('You have used $0.00 today.')->assertSee('Everyone together this month: $0.04.');
    }
}
