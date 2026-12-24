<?php

namespace Tests\Feature\Trips;

use App\Domain\Access\Role;
use App\Domain\Access\Sharing;
use App\Domain\Access\TripLinks;
use App\Models\Membership;
use App\Models\Trip;
use App\Models\TripLink;
use App\Models\User;
use BWH\Auth\OAuth\Admissions\ApplicationAdmissionsClient;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\Testing\FakeApplicationInviteLinks;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/** Links an owner shares themselves, each for one person. */
final class TripLinksTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    private FakeApplicationInviteLinks $provider;

    private User $owner;

    private Trip $trip;

    /** @var array<string, list<int>> the links each subject used at the provider */
    private array $used = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Mail::fake();
        config([
            'bherila-auth.oauth_client.provider' => 'test',
            'bherila-auth.oauth_client.base_url' => 'https://id.example.test',
            'bherila-auth.oauth_client.client_id' => 'trips-client',
            'bherila-auth.oauth_client.client_secret' => 'trips-secret',
        ]);
        Http::preventStrayRequests();
        Http::fake(['https://id.example.test/*' => function ($request) {
            parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
            $subject = is_string($query['subject'] ?? null) ? $query['subject'] : '';
            $rows = array_map(fn (int $link): array => ['id' => $link, 'subject' => $subject, 'code_id' => $link,
                'redeemed_at' => '2026-12-28T10:00:00+00:00', 'payload' => ['trip' => 'x']], $this->used[$subject] ?? []);

            return Http::response(['contract_version' => 1, 'application' => 'trips', 'redemptions' => $rows, 'next_after' => null]);
        }]);
        $this->provider = FakeApplicationInviteLinks::swap(remaining: 4);
        $this->owner = $this->person('Benjamin');
        $this->trip = $this->trip($this->owner);
    }

    /** @param array<string, mixed> $data */
    private function link(array $data = []): TripLink
    {
        $id = $this->actingAs($this->owner)->postJson("/trips/{$this->trip->id}/links", $data + ['role' => 'editor'])->assertCreated()->json('link.id');

        return TripLink::query()->whereKey($id)->sole();
    }

    private function asGuest(): static
    {
        $this->app['auth']->forgetGuards();

        return $this->flushSession();
    }

    /** Someone signed up through the link at the provider and now signs in here. */
    private function signedUpWith(TripLink $link, string $name): User
    {
        $this->provider->markUsed($link->provider_link_id);
        $person = $this->person($name);
        $this->used[(string) $person->oauth_subject] = [$link->provider_link_id];

        return $person;
    }

    public function test_the_owner_makes_a_link_and_can_copy_it_again(): void
    {
        $link = $this->link(['traveler_name' => 'Kath']);
        $url = route('join', ['code' => $link->code]);

        $this->getJson("/trips/{$this->trip->id}/members")->assertHeader('Cache-Control', 'no-store, private')
            ->assertJsonPath('links.0.url', $url)->assertJsonPath('links.0.name', 'Kath')->assertJsonPath('links.0.used', false)
            ->assertJsonPath('people.1.name', 'Kath');
        self::assertStringNotContainsString((string) $link->code, json_encode(DB::table('trip_links')->sole(), JSON_THROW_ON_ERROR));

        // Others on the trip neither see nor make links, and strangers learn nothing.
        $mary = $this->person('Mary');
        $this->share($this->trip, $mary, Role::Editor);
        $this->actingAs($mary)->getJson("/trips/{$this->trip->id}/members")->assertJsonPath('links', []);
        $this->postJson("/trips/{$this->trip->id}/links", ['role' => 'viewer'])->assertForbidden();
        $this->deleteJson("/trip-links/{$link->id}")->assertForbidden();
        $this->actingAs($this->person('Stranger'))->deleteJson("/trip-links/{$link->id}")->assertNotFound();
        $this->actingAs($this->owner)->postJson("/trips/{$this->trip->id}/links", ['role' => 'owner'])->assertJsonValidationErrors('role');
    }

    public function test_a_visitor_sees_who_invited_them_and_opening_the_link_uses_nothing(): void
    {
        $link = $this->link();

        $this->asGuest()->get("/join/{$link->code}")->assertOk()
            ->assertSee('Benjamin invited you to')->assertSee((string) $link->provider_url)
            ->assertHeader('Referrer-Policy', 'no-referrer')->assertHeader('Cache-Control', 'no-store, private')
            ->assertHeader('X-Robots-Tag', 'noindex, nofollow, noarchive');
        self::assertSame('active', $link->refresh()->status);
        $this->get('/join/NOSUCH-LINK')->assertNotFound()->assertSee('This link has ended')->assertDontSee('Benjamin');
        $url = route('join', ['code' => $link->code]);
        $this->post($url)->assertRedirect(route('login', ['redirect' => $url]));
    }

    public function test_someone_with_an_account_joins_and_nobody_else_can(): void
    {
        $link = $this->link(['traveler_name' => 'Kath']);
        $code = (string) $link->code;
        $kath = $this->person('Katherine');

        $this->actingAs($kath)->get("/join/{$code}")->assertOk()->assertSee('You will join as Katherine');
        $this->post("/join/{$code}")->assertRedirect("/trips/{$this->trip->id}");

        $membership = $this->trip->memberships()->where('user_id', $kath->id)->sole();
        self::assertSame([Role::Editor, $this->owner->id], [$membership->role, $membership->invited_by_id]);
        self::assertSame($membership->id, $this->trip->travelers()->where('name', 'Kath')->value('membership_id'));
        // Ended at the provider too, so it cannot also bring in a newcomer.
        self::assertSame('revoked', $this->provider->links((string) $this->owner->oauth_subject)[0]->status);
        self::assertSame(['used', null], [$link->refresh()->status, $link->code]);

        $this->get("/join/{$code}")->assertRedirect("/trips/{$this->trip->id}");
        $mary = $this->person('Mary');
        $this->actingAs($mary)->get("/join/{$code}")->assertNotFound();
        $this->post("/join/{$code}")->assertStatus(410)->assertSee('This link has ended');
        self::assertFalse($this->trip->memberships()->where('user_id', $mary->id)->exists());
    }

    public function test_someone_already_on_the_trip_does_not_use_the_link_up(): void
    {
        $link = $this->link();

        $this->get("/join/{$link->code}")->assertRedirect("/trips/{$this->trip->id}");
        $this->post("/join/{$link->code}")->assertRedirect("/trips/{$this->trip->id}");

        self::assertSame('active', $link->refresh()->status);
        self::assertSame(1, $this->trip->memberships()->count());
    }

    public function test_a_newcomer_gets_the_trip_when_they_first_sign_in(): void
    {
        $link = $this->link(['role' => 'viewer', 'traveler_name' => 'Kath']);
        $kath = $this->signedUpWith($link, 'Katherine');

        self::assertSame(1, app(TripLinks::class)->claimFor($kath));
        self::assertSame(0, app(TripLinks::class)->claimFor($kath));

        $membership = $this->trip->memberships()->where('user_id', $kath->id)->sole();
        self::assertSame(Role::Viewer, $membership->role);
        self::assertSame($membership->id, $this->trip->travelers()->where('name', 'Kath')->value('membership_id'));
        $this->actingAs($this->owner)->getJson("/trips/{$this->trip->id}/members")->assertJsonPath('links', []);
    }

    public function test_someone_with_an_account_cannot_take_a_link_a_newcomer_just_used(): void
    {
        $link = $this->link();
        $code = (string) $link->code;
        $kath = $this->signedUpWith($link, 'Katherine');

        $mary = $this->person('Mary');
        $this->actingAs($mary)->post("/join/{$code}")->assertStatus(410);
        self::assertFalse($this->trip->memberships()->where('user_id', $mary->id)->exists());
        // The owner sees it was used, and the newcomer still gets the trip by opening the link again.
        $this->actingAs($this->owner)->getJson("/trips/{$this->trip->id}/members")->assertJsonPath('links.0.used', true)->assertJsonPath('links.0.url', null);
        $this->actingAs($kath)->get("/join/{$code}")->assertRedirect("/trips/{$this->trip->id}");
    }

    public function test_a_provider_outage_never_stops_a_sign_in_and_is_made_up_for_later(): void
    {
        $link = $this->link();
        $kath = $this->signedUpWith($link, 'Katherine');
        $working = Http::getFacadeRoot();
        Http::swap(new Factory);
        Http::fake(['*' => Http::response('', 503)]);
        self::assertSame(0, app(TripLinks::class)->claimFor($kath));

        Http::swap($working);
        $this->app->forgetInstance(ApplicationAdmissionsClient::class);
        self::assertSame(1, app(TripLinks::class)->claimFor($kath));
    }

    public function test_someone_whose_sign_in_missed_their_link_gets_the_trip_by_pressing_join(): void
    {
        $link = $this->link();
        $code = (string) $link->code;
        $kath = $this->signedUpWith($link, 'Katherine');

        $this->actingAs($kath)->get("/join/{$code}")->assertOk();
        $this->post("/join/{$code}")->assertRedirect("/trips/{$this->trip->id}");
        self::assertTrue($this->trip->memberships()->where('user_id', $kath->id)->exists());
    }

    public function test_a_full_trip_does_not_keep_someone_from_their_other_trips(): void
    {
        $first = $this->link();
        $full = $this->trip;
        $this->trip = $this->trip($this->owner);
        $second = $this->link();
        for ($n = $full->memberships()->count(); $n < Sharing::MAX_MEMBERS; $n++) {
            $this->share($full, $this->person("Guest{$n}"));
        }
        $kath = $this->signedUpWith($first, 'Katherine');
        $this->provider->markUsed($second->provider_link_id);
        $this->used[(string) $kath->oauth_subject][] = $second->provider_link_id;

        self::assertSame(1, app(TripLinks::class)->claimFor($kath));
        self::assertTrue($this->trip->memberships()->where('user_id', $kath->id)->exists());
    }

    public function test_cancelling_and_deleting_the_trip_end_links_at_the_provider(): void
    {
        [$cancelled, $used, $kept, $other] = [$this->link(), $this->link(), $this->link(), $this->link()];
        $code = (string) $cancelled->code;
        $this->provider->markUsed($used->provider_link_id);

        $this->deleteJson("/trip-links/{$cancelled->id}")->assertNoContent();
        $this->deleteJson("/trip-links/{$used->id}")->assertStatus(409)->assertJsonPath('message', 'Someone already joined with this link.');
        $this->asGuest()->get("/join/{$code}")->assertNotFound()->assertDontSee('Benjamin');
        // Used after all, but cancelled here: it does not bring anyone in.
        $late = $this->signedUpWith($cancelled, 'Late');
        self::assertSame(0, app(TripLinks::class)->claimFor($late));

        $this->actingAs($this->owner)->deleteJson("/trips/{$this->trip->id}")->assertNoContent();
        $statuses = array_column(array_map(fn ($link): array => ['id' => $link->id, 'status' => $link->status], $this->provider->links((string) $this->owner->oauth_subject)), 'status', 'id');
        self::assertSame(['revoked', 'revoked'], [$statuses[$kept->provider_link_id], $statuses[$other->provider_link_id]]);
        self::assertSame(0, TripLink::query()->count());
    }

    public function test_refusals_are_explained_and_leave_nothing_behind(): void
    {
        $this->provider->refuseNext(ApplicationInvitationError::InviteAllowanceSpent);
        $this->actingAs($this->owner)->postJson("/trips/{$this->trip->id}/links", ['role' => 'editor', 'traveler_name' => 'Kath'])
            ->assertForbidden()->assertJsonPath('message', 'You cannot invite new people right now. Someone who already uses '.config('app.name').' can still be added by email.');
        $this->provider->refuseNext(ApplicationInvitationError::Unavailable);
        $this->postJson("/trips/{$this->trip->id}/links", ['role' => 'editor'])->assertStatus(503);
        self::assertSame([0, 1], [TripLink::query()->count(), $this->trip->travelers()->count()]);

        // The trip is full of travelers: the link the provider just made is ended again.
        foreach (range(2, 12) as $n) {
            $this->travels($this->trip, "Traveler {$n}");
        }
        $this->postJson("/trips/{$this->trip->id}/links", ['role' => 'editor', 'traveler_name' => 'Kath'])->assertJsonValidationErrors('name');
        self::assertSame('revoked', $this->provider->links((string) $this->owner->oauth_subject)[0]->status);
        self::assertSame(0, TripLink::query()->count());
    }

    public function test_someone_also_invited_by_email_has_one_membership(): void
    {
        $link = $this->link(['role' => 'viewer']);
        $pending = $this->trip->memberships()->create(['email' => 'katherine@example.test', 'role' => Role::Editor, 'invited_by_id' => $this->owner->id]);

        $this->actingAs($kath = $this->person('Katherine'))->post("/join/{$link->code}")->assertRedirect("/trips/{$this->trip->id}");

        self::assertSame([$pending->id], Membership::query()->where('user_id', $kath->id)->pluck('id')->all());
        self::assertSame(Role::Editor, $pending->refresh()->role);
    }
}
