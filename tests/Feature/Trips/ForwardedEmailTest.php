<?php

namespace Tests\Feature\Trips;

use App\Domain\Access\Role;
use App\Domain\Mail\EmailStatus;
use App\Domain\Mail\ReceiveEmail;
use App\Domain\Mail\TripAddress;
use App\Domain\Plans\PlanKind;
use App\Jobs\ReadForwardedEmail;
use App\Models\AiKey;
use App\Models\ForwardedEmail;
use App\Models\Plan;
use App\Models\RequestHistory;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

final class ForwardedEmailTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    private const FLIGHT = [
        'kind' => 'flight', 'title' => 'United 1234', 'start_date' => '2026-12-23', 'start_time' => '08:00', 'start_zone' => 'America/Los_Angeles',
        'end_date' => '2026-12-23', 'end_time' => '16:25', 'end_zone' => 'America/New_York', 'start_place' => 'SFO', 'end_place' => 'EWR',
        'provider' => 'United', 'confirmation' => 'ABC123', 'price' => 412.5, 'currency' => 'usd',
    ];

    private User $owner;

    private Trip $trip;

    protected function setUp(): void
    {
        parent::setUp();
        config(['trip_mail.domain' => 'trips.example.test', 'trip_mail.brevo.token' => 'secret', 'services.brevo.key' => 'brevo-key']);
        Http::preventStrayRequests();
        $this->owner = $this->person('Benjamin');
        $this->trip = $this->trip($this->owner);
        AiKey::query()->create(['user_id' => $this->owner->id, 'provider' => 'anthropic', 'key' => 'owners-key-0123456789']);
    }

    /** @param list<array<string, mixed>> $bookings */
    private function modelFinds(array $bookings): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response([
            'id' => 'msg', 'type' => 'message', 'role' => 'assistant', 'stop_reason' => 'tool_use',
            'content' => [['type' => 'tool_use', 'id' => 't', 'name' => 'report_bookings', 'input' => ['bookings' => $bookings]]],
            'usage' => ['input_tokens' => 10_000, 'output_tokens' => 1_000],
        ])]);
    }

    /**
     * @param  array<string, mixed>  $more
     * @return TestResponse<JsonResponse>
     */
    private function deliver(string $id = 'm1', string $from = 'benjamin@example.test', array $more = [], string $token = 'secret'): TestResponse
    {
        return $this->postJson('/api/inbound-mail/brevo', ['items' => [$more + [
            'MessageId' => "<{$id}@example.test>", 'From' => ['Name' => 'B', 'Address' => $from], 'Recipients' => [TripAddress::of($this->trip)],
            'Subject' => 'Fwd: Your flight', 'RawTextBody' => 'United 1234, confirmation ABC123',
        ]]], ['Authorization' => 'Bearer '.$token]);
    }

    private function email(): ForwardedEmail
    {
        return ForwardedEmail::query()->latest('id')->firstOrFail();
    }

    public function test_the_webhook_needs_its_token_and_is_off_without_one(): void
    {
        $this->deliver(token: 'wrong')->assertUnauthorized();
        config(['trip_mail.brevo.max_request_bytes' => 10]);
        $this->deliver()->assertStatus(413);
        config(['trip_mail.brevo.token' => null]);
        $this->deliver(token: '')->assertNotFound();
        self::assertSame(0, ForwardedEmail::query()->count());
    }

    public function test_a_forwarded_confirmation_becomes_a_plan_and_its_text_is_deleted(): void
    {
        $this->modelFinds([self::FLIGHT]);
        $this->deliver()->assertOk()->assertExactJson(['filed' => 1, 'failed' => 0]);

        $plan = Plan::query()->sole();
        self::assertSame([PlanKind::Flight, 'ABC123', 41250, 'USD', $this->owner->id], [$plan->kind, $plan->confirmation, $plan->price_cents, $plan->currency, $plan->created_by_id]);
        self::assertSame('2026-12-23 16:00', $plan->starts_at->format('Y-m-d H:i'));
        self::assertSame(EmailStatus::Done, $this->email()->status);
        self::assertNull($this->email()->content);
        $this->actingAs($this->owner)->get("/trips/{$this->trip->id}")->assertOk()->assertSee('Added United 1234.');

        // The provider delivering it again changes nothing.
        $this->deliver()->assertExactJson(['filed' => 0, 'failed' => 0]);
        Http::assertSentCount(1);
    }

    public function test_when_the_ai_service_is_down_the_queue_tries_again_later(): void
    {
        Queue::fake();
        Http::fake(['api.anthropic.com/*' => Http::response('down', 500)]);
        $this->deliver()->assertOk()->assertJson(['filed' => 1]);
        self::assertSame(EmailStatus::Reading, $this->email()->status);
        Queue::assertPushed(ReadForwardedEmail::class, 1);

        (new ReadForwardedEmail($this->email()->id))->failed(null);
        self::assertSame(EmailStatus::Failed, $this->email()->status);

        // Someone who clicks gets the answer at once.
        $this->actingAs($this->owner)->postJson("/emails/{$this->email()->id}/read")->assertOk();
        self::assertSame(EmailStatus::Failed, $this->email()->status);
        Queue::assertPushed(ReadForwardedEmail::class, 1);
    }

    public function test_mail_for_another_application_is_ignored(): void
    {
        $this->deliver(more: ['Recipients' => ['reply@other.example.test', 'trip-aaaaaaaaaaaa@trips.example.test']])->assertOk()->assertJson(['filed' => 0]);
        self::assertSame(0, ForwardedEmail::query()->count());
    }

    public function test_mail_from_someone_who_cannot_edit_waits_for_someone_who_can(): void
    {
        $viewer = $this->person('Viewer');
        $this->share($this->trip, $viewer);
        $this->modelFinds([self::FLIGHT]);
        $this->deliver('m1', 'viewer@example.test');
        $this->deliver('m2', 'airline@example.test');
        Http::assertNothingSent();
        self::assertSame(2, ForwardedEmail::query()->where('status', EmailStatus::Held)->count());

        $email = $this->email();
        $this->actingAs($viewer)->get("/trips/{$this->trip->id}")->assertOk()->assertDontSee('airline@example.test')->assertDontSee((string) TripAddress::of($this->trip));
        $this->postJson("/emails/{$email->id}/read")->assertForbidden();
        $this->actingAs($this->owner)->postJson("/emails/{$email->id}/read")->assertOk();
        self::assertSame($this->owner->id, Plan::query()->sole()->created_by_id);
    }

    public function test_strangers_cannot_fill_a_trip_with_waiting_mail(): void
    {
        for ($i = 0; $i < ReceiveEmail::MAX_HELD + 3; $i++) {
            $this->deliver('m'.$i, 'spam@example.test')->assertOk();
        }
        self::assertSame(ReceiveEmail::MAX_HELD, ForwardedEmail::query()->count());
    }

    public function test_a_changed_booking_updates_its_plan_and_can_be_undone(): void
    {
        $plan = $this->plan($this->trip, PlanKind::Flight, 'United 1234', '2026-12-23 08:00', '2026-12-23 16:25', 'America/Los_Angeles', ['start_place' => 'SFO', 'end_place' => 'EWR', 'confirmation' => 'abc-123', 'notes' => 'Sit on the left']);
        $this->modelFinds([['start_time' => '10:00', 'end_time' => '18:25', 'notes' => 'Terminal 3'] + self::FLIGHT]);
        $this->deliver();

        $plan->refresh();
        self::assertSame(['2026-12-23 10:00', 'Sit on the left'], [$plan->starts_local->format('Y-m-d H:i'), $plan->notes]);
        self::assertSame(1, Plan::query()->count());

        $this->actingAs($this->owner)->postJson("/emails/{$this->email()->id}/undo")->assertOk();
        self::assertSame(['2026-12-23 08:00', 'abc-123', null], [$plan->refresh()->starts_local->format('Y-m-d H:i'), $plan->confirmation, $plan->price_cents]);
        self::assertSame(EmailStatus::Undone, $this->email()->status);
    }

    public function test_an_email_read_before_plans_had_another_field_can_still_be_undone(): void
    {
        $this->modelFinds([self::FLIGHT]);
        $this->deliver();
        $email = $this->email();
        $email->update(['changes' => array_map(fn (array $change): array => ['after' => array_diff_key($change['after'], ['renters' => true])] + $change, $email->changes ?? [])]);

        $this->actingAs($this->owner)->postJson("/emails/{$email->id}/undo")->assertOk();
        self::assertSame([0, EmailStatus::Undone], [Plan::query()->count(), $this->email()->status]);
    }

    public function test_undo_keeps_a_car_that_got_a_renter_since_an_older_email_was_read(): void
    {
        $this->modelFinds([['kind' => 'car', 'title' => 'SUV', 'start_date' => '2026-12-23', 'start_zone' => 'America/New_York', 'end_date' => '2026-12-27']]);
        $this->deliver();
        $email = $this->email();
        $email->update(['changes' => array_map(fn (array $change): array => ['after' => array_diff_key($change['after'], ['renters' => true])] + $change, $email->changes ?? [])]);
        Plan::query()->sole()->update(['renters' => [$this->trip->travelers()->firstOrFail()->id]]);

        $this->actingAs($this->owner)->postJson("/emails/{$email->id}/undo")->assertOk();
        self::assertSame('SUV', Plan::query()->sole()->title);
        self::assertStringContainsString('SUV', (string) $this->email()->note);
    }

    public function test_undo_removes_added_plans_but_keeps_one_changed_since(): void
    {
        $this->modelFinds([self::FLIGHT, ['kind' => 'lodging', 'title' => 'Hotel', 'start_date' => '2026-12-23', 'start_zone' => 'America/New_York', 'end_date' => '2026-12-27']]);
        $this->deliver();
        Plan::query()->where('kind', PlanKind::Lodging)->sole()->update(['notes' => 'Ask for a cot']);

        $this->actingAs($this->owner)->postJson("/emails/{$this->email()->id}/undo")->assertOk();
        self::assertSame('Hotel', Plan::query()->sole()->title);
        self::assertStringContainsString('Hotel', (string) $this->email()->note);
    }

    public function test_two_legs_and_two_rooms_under_one_number_stay_separate(): void
    {
        $back = ['title' => 'United 1235', 'start_date' => '2026-12-27', 'end_date' => '2026-12-27', 'start_place' => 'EWR', 'end_place' => 'SFO', 'start_zone' => 'America/New_York', 'end_zone' => 'America/Los_Angeles'] + self::FLIGHT;
        $room = ['kind' => 'lodging', 'title' => 'Hotel', 'start_date' => '2026-12-23', 'start_zone' => 'America/New_York', 'end_date' => '2026-12-27', 'confirmation' => 'H1'];
        $this->modelFinds([self::FLIGHT, $back, $room, $room]);
        $this->deliver('m1');
        $this->assertDatabaseCount('plans', 4);
        $this->deliver('m2');
        $this->assertDatabaseCount('plans', 4);
        self::assertSame('Everything in it was already on the trip.', $this->email()->note);
    }

    public function test_bookings_go_to_the_travelers_they_name_or_the_person_who_sent_them(): void
    {
        $kath = $this->person('Katherine');
        $this->travels($this->trip, 'Katherine', $this->share($this->trip, $kath, Role::Editor));
        $this->travels($this->trip, 'Junior');
        AiKey::query()->create(['user_id' => $kath->id, 'provider' => 'anthropic', 'key' => 'kaths-key-0123456789']);
        $mine = $this->plan($this->trip, PlanKind::Flight, 'United 1234', '2026-12-23 08:00', null, 'America/Los_Angeles', ['start_place' => 'SFO', 'end_place' => 'EWR'], [$this->trip->travelers()->firstOrFail()]);
        $hotel = ['kind' => 'lodging', 'title' => 'Hotel', 'start_date' => '2026-12-23', 'start_zone' => 'America/New_York'];
        $this->modelFinds([self::FLIGHT, ['title' => 'United 9', 'confirmation' => 'KID1', 'travelers' => ['junior', 'Somebody']] + self::FLIGHT, $hotel]);
        $this->deliver(from: 'katherine@example.test');

        // The same flight as Benjamin's, but her own booking.
        self::assertNull($mine->refresh()->confirmation);
        $names = fn (string $title): array => Plan::query()->where('title', $title)->latest('id')->firstOrFail()->travelers->pluck('name')->all();
        self::assertSame([['Katherine'], ['Junior'], []], [$names('United 1234'), $names('United 9'), $names('Hotel')]);
    }

    public function test_a_childs_booking_does_not_replace_the_parents_on_the_same_flight(): void
    {
        $this->travels($this->trip, 'Junior');
        $parents = $this->plan($this->trip, PlanKind::Flight, 'United 1234', '2026-12-23 08:00', null, 'America/Los_Angeles', ['start_place' => 'SFO', 'end_place' => 'EWR'], [$this->trip->travelers()->firstOrFail()]);
        $this->modelFinds([['travelers' => ['Junior']] + self::FLIGHT]);
        $this->deliver();

        self::assertNull($parents->refresh()->confirmation);
        self::assertSame(['Junior'], Plan::query()->whereKeyNot($parents->id)->sole()->travelers->pluck('name')->all());
    }

    public function test_a_cancellation_is_reported_and_deletes_nothing(): void
    {
        $this->plan($this->trip, PlanKind::Flight, 'United 1234', '2026-12-23 08:00', null, 'America/Los_Angeles', ['start_place' => 'SFO', 'end_place' => 'EWR', 'confirmation' => 'ABC123']);
        $this->modelFinds([['cancelled' => true] + self::FLIGHT]);
        $this->deliver();
        self::assertSame(1, Plan::query()->count());
        self::assertStringContainsString('cancelled', (string) $this->email()->note);
    }

    public function test_what_the_model_says_is_checked_like_typed_input(): void
    {
        $this->modelFinds([
            ['kind' => 'yacht'] + self::FLIGHT,
            ['start_date' => 'tomorrow'] + self::FLIGHT,
            ['end_date' => '2026-12-01'] + self::FLIGHT,
            ['title' => ['x']] + self::FLIGHT,
            ['title' => 'Kept', 'currency' => 'dollars', 'end_zone' => 'Mars/Base', 'provider' => str_repeat('x', 500)] + self::FLIGHT,
        ]);
        $this->deliver();
        $plan = Plan::query()->sole();
        self::assertSame(['Kept', null, null], [$plan->title, $plan->price_cents, $plan->provider]);
        self::assertStringContainsString('4 bookings could not be added.', (string) $this->email()->note);
    }

    public function test_history_distinguishes_a_rejected_return_leg_from_one_the_reader_never_supplied(): void
    {
        $this->modelFinds([self::FLIGHT, [
            'start_place' => 'EWR', 'end_place' => 'SFO', 'end_date' => '2026-12-20',
        ] + self::FLIGHT]);
        $this->deliver()->assertOk();
        $copy = RequestHistory::query()->sole();
        self::assertSame('done', $copy->outcome);
        self::assertSame(2, $copy->payload['booking_count']);
        self::assertSame(['added', 'invalid'], array_column($copy->payload['bookings'], 'outcome'));
        self::assertSame('SFO', $copy->payload['bookings'][1]['end_place']);
        self::assertSame(['end_date'], $copy->payload['bookings'][1]['invalid_fields']);
        self::assertSame([Plan::query()->sole()->id], $copy->payload['plan_ids']);
    }

    public function test_a_flight_in_an_email_is_on_its_airports_clocks(): void
    {
        $this->modelFinds([['start_zone' => 'America/New_York', 'end_zone' => 'Mars/Base', 'start_place' => 'sfo'] + self::FLIGHT]);
        $this->deliver();
        $plan = Plan::query()->sole();
        self::assertSame(['SFO', 'America/Los_Angeles', '08:00', 'America/New_York', '16:25'], [$plan->start_place, $plan->start_zone, $plan->starts_local->format('H:i'), $plan->end_zone, $plan->ends_local?->format('H:i')]);
    }

    public function test_a_saved_key_is_encrypted_and_never_shown_again(): void
    {
        $this->actingAs($this->owner)->putJson('/ai-key', ['provider' => 'gemini', 'key' => 'my-own-key-0123456789'])->assertOk();
        self::assertStringNotContainsString('my-own-key', (string) DB::table('ai_keys')->value('key'));
        $this->get('/settings')->assertOk()->assertSee('Gemini (Google) key saved')->assertDontSee('my-own-key');
        $this->putJson('/ai-key', ['provider' => 'other', 'key' => 'short'])->assertJsonValidationErrors(['provider', 'key']);
        $this->deleteJson('/ai-key')->assertNoContent();
        self::assertSame(0, AiKey::query()->count());
    }

    public function test_a_refused_key_is_explained_and_the_email_is_kept(): void
    {
        Http::fake(['api.anthropic.com/*' => Http::response(['type' => 'error', 'error' => ['type' => 'authentication_error', 'message' => 'invalid x-api-key']], 401)]);
        $this->deliver();
        self::assertSame('Benjamin\'s AI key was refused. They can replace it in Settings.', $this->email()->note);
        self::assertNotNull($this->email()->content);
    }

    public function test_each_person_uses_their_own_key_and_never_someone_elses(): void
    {
        $this->modelFinds([self::FLIGHT]);
        $editor = $this->person('Editor');
        $this->share($this->trip, $editor, Role::Editor);

        $this->deliver(from: 'editor@example.test');
        Http::assertNothingSent();
        self::assertStringContainsString('Editor has no AI key yet.', (string) $this->email()->note);
        $this->actingAs($editor)->get('/settings')->assertOk()->assertSee('No key saved');

        $this->actingAs($this->owner)->postJson("/emails/{$this->email()->id}/read")->assertOk();
        Http::assertSent(fn ($request): bool => $request->hasHeader('x-api-key', 'owners-key-0123456789'));
        $this->assertDatabaseCount('plans', 1);
    }

    public function test_a_pdf_is_read_and_other_files_are_not(): void
    {
        Http::fake(['api.brevo.com/*' => Http::response('%PDF-1.4 ticket')]);
        $this->modelFinds([]);
        $this->deliver(more: ['Attachments' => [
            ['Name' => 'ticket.pdf', 'ContentType' => 'application/pdf', 'ContentLength' => 15, 'DownloadToken' => 'tok/1'],
            ['Name' => 'logo.png', 'ContentType' => 'image/png', 'ContentLength' => 15, 'DownloadToken' => 'tok2'],
        ]]);
        Http::assertSentCount(2);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.brevo.com/v3/inbound/attachments/tok%2F1' && $request->hasHeader('api-key', 'brevo-key'));
        Http::assertSent(fn ($request): bool => str_contains($request->url(), 'anthropic') && str_contains($request->body(), base64_encode('%PDF-1.4 ticket')));
    }

    public function test_an_html_only_confirmation_is_read_without_its_markup(): void
    {
        $this->modelFinds([]);
        $this->deliver(more: ['RawTextBody' => 'View in a browser', 'RawHtmlBody' => '<style>.x{color:red}</style><table><tr><td>Check-in</td><td>Dec 23 &amp; after 3 PM</td></tr></table>']);
        Http::assertSent(fn ($request): bool => str_contains($request->body(), 'Check-in | Dec 23 & after 3 PM') && ! str_contains($request->body(), 'color:red'));
    }

    public function test_an_editor_can_replace_the_address(): void
    {
        $old = TripAddress::of($this->trip);
        $editor = $this->person('Editor');
        $this->share($this->trip, $editor, Role::Editor);
        $this->actingAs($editor)->postJson("/trips/{$this->trip->id}/mail-address")->assertOk();
        self::assertNotSame($old, TripAddress::of($this->trip->refresh()));
        $this->deliver(more: ['Recipients' => [$old]])->assertJson(['filed' => 0]);
    }

    public function test_old_mail_is_deleted(): void
    {
        $this->deliver('m1', 'airline@example.test');
        $this->travel(ForwardedEmail::KEEP_DAYS + 1)->days();
        self::assertSame(0, Artisan::call('model:prune', ['--model' => [ForwardedEmail::class]]));
        self::assertSame(0, ForwardedEmail::query()->count());
    }
}
