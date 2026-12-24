<?php

namespace Tests\Feature\Trips;

use App\Domain\Access\InvitationStatus;
use App\Domain\Access\Role;
use App\Domain\Access\Sharing;
use App\Domain\Plans\PlanKind;
use App\Jobs\AdmitInvitedPerson;
use App\Jobs\EmailAboutSharing;
use App\Mail\SharedWithYouMail;
use App\Models\Membership;
use App\Models\Plan;
use App\Models\Trip;
use App\Models\User;
use BWH\Auth\OAuth\Invitations\AddressInvitations;
use BWH\Auth\OAuth\Invitations\ApplicationInvitationError;
use BWH\Auth\OAuth\Invitations\ApplicationInvitations;
use BWH\Auth\OAuth\Invitations\InvitationStatus as ProviderStatus;
use BWH\Auth\OAuth\Invitations\InviteAuthority;
use BWH\Auth\OAuth\Invitations\IssuedInvitation;
use BWH\Auth\OAuth\Invitations\RevokedInvitation;
use BWH\Auth\Testing\FakeApplicationInvitations;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use SensitiveParameter;
use Tests\TestCase;

final class SharingTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
    }

    public function test_someone_with_an_account_joins_at_once(): void
    {
        $owner = $this->person('Benjamin');
        $mary = $this->person('Mary');
        $trip = $this->trip($owner);

        $this->actingAs($owner)->postJson("/trips/{$trip->id}/members", ['email' => ' MARY@example.test', 'role' => 'viewer'])
            ->assertCreated();
        $this->getJson("/trips/{$trip->id}/members")->assertJsonPath('people.1.name', 'Mary')->assertJsonPath('people.1.pending', false);
        Mail::assertSent(SharedWithYouMail::class, fn (SharedWithYouMail $m): bool => $m->hasTo('mary@example.test') && str_contains($m->render(), route('trips.show', $trip)));
        $this->actingAs($mary)->get("/trips/{$trip->id}")->assertOk();
        $this->get('/trips')->assertOk()->assertSee('Shared by Benjamin');
        $this->actingAs($owner)->postJson("/trips/{$trip->id}/members", ['email' => 'mary@example.test', 'role' => 'editor'])->assertJsonValidationErrors('email');
    }

    public function test_the_email_goes_only_to_someone_who_is_still_on_the_trip(): void
    {
        Queue::fake([EmailAboutSharing::class]);
        $owner = $this->person('Benjamin');
        [$mary, $john, $anna] = [$this->person('Mary'), $this->person('John'), $this->person('Anna')];
        $trip = $this->trip($owner);
        $this->actingAs($owner);
        foreach ([$mary, $john, $anna] as $person) {
            $this->postJson("/trips/{$trip->id}/members", ['email' => $person->email, 'role' => 'viewer'])->assertCreated();
        }

        $this->deleteJson('/members/'.Membership::query()->where('user_id', $mary->id)->sole()->id)->assertNoContent();
        $john->forceFill(['disabled_at' => now()])->save();
        $trip->update(['title' => 'A new name']);
        Queue::pushed(EmailAboutSharing::class)->each(fn (EmailAboutSharing $job) => $job->handle());

        Mail::assertOutgoingCount(1);
        Mail::assertSent(SharedWithYouMail::class, fn (SharedWithYouMail $m): bool => $m->hasTo($anna->email) && $m->title === 'A new name' && $m->inviter === 'Benjamin');
    }

    public function test_someone_new_joins_when_they_sign_in_with_that_address(): void
    {
        $provider = FakeApplicationInvitations::swap();
        $owner = $this->person('Benjamin');
        $trip = $this->trip($owner);
        $this->actingAs($owner)->postJson("/trips/{$trip->id}/members", ['email' => 'katherine@example.test', 'role' => 'editor'])->assertCreated();
        $this->getJson("/trips/{$trip->id}/members")->assertJsonPath('people.1.invitation', 'sent')->assertJsonPath('people.1.pending', true);
        $provider->assertCreated('katherine@example.test', actor: (string) $owner->oauth_subject);
        Mail::assertNothingOutgoing();

        $katherine = $this->person('Katherine');
        $this->actingAs($katherine)->get("/trips/{$trip->id}")->assertNotFound();
        self::assertSame(1, app(Sharing::class)->applyPending($katherine, 'Katherine@Example.test'));
        $this->get("/trips/{$trip->id}")->assertOk()->assertSee('data-action="add-plan"', false);
    }

    public function test_two_trips_share_one_invitation_which_ends_with_the_last(): void
    {
        $provider = FakeApplicationInvitations::swap();
        $owner = $this->person('Benjamin');
        [$first, $second] = [$this->trip($owner), $this->trip($owner)];
        $this->actingAs($owner);
        foreach ([$first, $second] as $trip) {
            $this->postJson("/trips/{$trip->id}/members", ['email' => 'new@example.test', 'role' => 'viewer'])->assertCreated();
        }
        self::assertCount(1, $provider->calls('create'));
        self::assertCount(1, $provider->calls('resend'));

        $this->deleteJson('/members/'.$first->memberships()->where('email', 'new@example.test')->value('id'))->assertNoContent();
        self::assertCount(0, $provider->calls('revoke'), 'The second trip still waits for them.');
        $this->deleteJson("/trips/{$second->id}")->assertNoContent();
        self::assertCount(1, $provider->calls('revoke'));
    }

    public function test_an_invitation_the_provider_refuses_is_shown_and_can_be_sent_again(): void
    {
        $provider = FakeApplicationInvitations::swap();
        $owner = $this->person('Benjamin');
        $trip = $this->trip($owner);
        $provider->refuseNext('create', ApplicationInvitationError::ActorNotEligible);
        $this->actingAs($owner)->postJson("/trips/{$trip->id}/members", ['email' => 'new@example.test', 'role' => 'viewer'])->assertCreated();
        $member = $trip->memberships()->where('email', 'new@example.test')->firstOrFail();
        self::assertSame(InvitationStatus::Failed, $member->invitation_status);

        $this->postJson("/members/{$member->id}/send-again")->assertOk();
        self::assertSame(InvitationStatus::Sent, $member->refresh()->invitation_status);
        $joined = $trip->memberships()->where('user_id', $owner->id)->value('id');
        $this->postJson("/members/{$joined}/send-again")->assertConflict();
    }

    public function test_an_invitation_ends_if_its_person_was_removed_while_it_was_being_sent(): void
    {
        $provider = FakeApplicationInvitations::swap();
        $owner = $this->person('Benjamin');
        $trip = $this->trip($owner);
        $member = app(Sharing::class)->invite($owner, $trip, 'new@example.test', Role::Viewer);
        $slow = new class($provider, $member) implements ApplicationInvitations
        {
            public function __construct(private readonly FakeApplicationInvitations $inner, private readonly Membership $member) {}

            public function create(string $actorSubject, #[SensitiveParameter] string $email): IssuedInvitation
            {
                $issued = $this->inner->create($actorSubject, $email);
                $this->member->delete();

                return $issued;
            }

            public function resend(string $actorSubject, int $invitationId): IssuedInvitation
            {
                return $this->inner->resend($actorSubject, $invitationId);
            }

            public function revoke(string $actorSubject, int $invitationId): RevokedInvitation
            {
                return $this->inner->revoke($actorSubject, $invitationId);
            }

            public function status(string $actorSubject, int $invitationId): ProviderStatus
            {
                return $this->inner->status($actorSubject, $invitationId);
            }

            public function authority(string $actorSubject): InviteAuthority
            {
                return $this->inner->authority($actorSubject);
            }
        };

        (new AdmitInvitedPerson($member->id, $owner->id))->handle(new AddressInvitations($slow));
        self::assertCount(1, $provider->calls('revoke'));
    }

    public function test_someone_already_named_is_invited_and_keeps_their_plans(): void
    {
        FakeApplicationInvitations::swap();
        $owner = $this->person('Benjamin');
        $trip = $this->trip($owner);
        $kath = $this->travels($trip, 'Kath');
        $url = "/trips/{$trip->id}/members";
        $this->actingAs($owner)->postJson($url, ['email' => 'katherine@example.test', 'role' => 'editor', 'traveler_id' => $kath->id])->assertCreated();
        $this->postJson($url, ['email' => 'other@example.test', 'role' => 'editor', 'traveler_id' => $kath->id])->assertJsonValidationErrors('email');
        self::assertSame(2, $trip->memberships()->count(), 'A refused invitation leaves nobody behind.');
        $this->postJson($url, ['email' => 'mary@example.test', 'role' => 'editor', 'traveler_name' => 'Mary'])->assertCreated();
        $this->getJson($url)->assertJsonCount(3, 'people')->assertJsonPath('people.1.name', 'Kath')->assertJsonPath('people.1.email', 'katherine@example.test');

        // Invited at a second address too: one person, still one traveler.
        $this->postJson($url, ['email' => 'k@example.test', 'role' => 'viewer'])->assertCreated();
        $katherine = $this->person('Katherine');
        app(Sharing::class)->applyPending($katherine, 'k@example.test');
        app(Sharing::class)->applyPending($katherine, 'katherine@example.test');
        self::assertSame($katherine->id, $trip->memberships()->whereKey($kath->refresh()->membership_id)->value('user_id'));
    }

    public function test_the_owner_changes_and_removes_people_and_people_can_leave(): void
    {
        $c = $this->christmas();
        $mary = Membership::query()->where('user_id', $c['mary']->id)->firstOrFail();
        $owner = Membership::query()->where('user_id', $c['benjamin']->id)->firstOrFail();

        $this->actingAs($c['katherine'])->putJson("/members/{$mary->id}", ['role' => 'viewer'])->assertForbidden();
        $this->deleteJson("/members/{$mary->id}")->assertForbidden();
        $this->actingAs($c['benjamin'])->putJson("/members/{$mary->id}", ['role' => 'viewer'])->assertOk();
        self::assertSame(Role::Viewer, $mary->refresh()->role);
        $this->deleteJson("/members/{$owner->id}")->assertJsonValidationErrors('member');

        // Leaving takes what was only for you along. What you shared with others stays.
        $dentist = $this->plan($c['trip'], PlanKind::Event, 'Dentist', '2026-12-22 09:00', for: [$c['travelers']['mary']]);
        $pickup = Plan::query()->where('title', 'Mary picks up Katherine')->firstOrFail();
        $this->actingAs($c['mary'])->deleteJson("/members/{$mary->id}")->assertNoContent();
        self::assertModelMissing($dentist);
        self::assertModelMissing($c['travelers']['mary']);
        self::assertSame(['Katherine'], $pickup->travelers()->pluck('name')->all());
        $this->get("/trips/{$c['trip']->id}")->assertNotFound();
    }

    public function test_the_owner_can_stop_traveling_and_still_owns_the_trip(): void
    {
        $c = $this->christmas();
        $this->actingAs($c['benjamin'])->deleteJson("/travelers/{$c['travelers']['benjamin']->id}")->assertNoContent();
        self::assertModelMissing($c['flight']);
        $this->getJson("/trips/{$c['trip']->id}/members")->assertJsonPath('people.2.role', 'owner')->assertJsonPath('people.2.traveler_id', null);
    }

    public function test_addresses_are_for_the_owner(): void
    {
        $c = $this->christmas();
        $url = "/trips/{$c['trip']->id}/members";
        $this->actingAs($c['mary'])->getJson($url)->assertOk()->assertDontSee('@example.test')->assertJsonPath('suggestions', []);
        $this->actingAs($c['benjamin'])->getJson($url)->assertOk()->assertSee('mary@example.test')->assertJsonCount(2, 'suggestions');
    }

    public function test_creating_and_deleting(): void
    {
        $this->actingAs($this->person('Benjamin'));
        $input = ['title' => 'Christmas', 'starts_on' => '2026-12-23', 'ends_on' => '2026-12-27'];
        $url = $this->postJson('/trips', $input + ['traveler' => 'Ben'])->assertCreated()->json('url');
        $this->get($url)->assertOk()->assertSee('Christmas')->assertSee('Ben ·');
        $trip = Trip::query()->sole();
        $this->postJson("{$url}/comments", ['body' => 'Hi'])->assertCreated();
        $this->deleteJson("/trips/{$trip->id}")->assertNoContent();
        foreach (['memberships', 'travelers', 'comments'] as $table) {
            $this->assertDatabaseEmpty($table);
        }

        // Someone who plans a trip without going on it.
        $url = $this->postJson('/trips', $input)->assertCreated()->json('url');
        $this->postJson("{$url}/plans", $this->planInput(['kind' => 'flight', 'title' => 'United 1']))->assertCreated();
        $this->get($url)->assertOk()->assertSee('United 1');
    }

    public function test_plan_input_is_checked(): void
    {
        $user = $this->person('Benjamin');
        $trip = $this->trip($user);
        $other = $this->trip($this->person('Mary'));
        $this->actingAs($user);
        $post = fn (array $more) => $this->postJson("/trips/{$trip->id}/plans", $this->planInput($more));

        $post(['start_zone' => 'Mars/Base'])->assertJsonValidationErrors('start_zone');
        $post(['end_date' => '2026-12-24', 'end_time' => '17:00'])->assertJsonValidationErrors('end_date');
        // 2:30 does not exist when the clocks go forward.
        $post(['start_date' => '2027-03-14', 'start_time' => '02:30'])->assertJsonValidationErrors('start_time');
        $post(['start_date' => '2027-03-13', 'end_date' => '2027-03-14', 'end_time' => '02:30'])->assertJsonValidationErrors('end_time');
        $post(['price_cents' => 100])->assertJsonValidationErrors('currency');
        $post(['kind' => 'ride', 'travelers' => [$other->travelers()->value('id')]])->assertJsonValidationErrors('travelers');
        // Across the date line a flight lands, by the clock, before it leaves.
        $post(['kind' => 'flight', 'start_zone' => 'Asia/Tokyo', 'end_date' => '2026-12-24', 'end_time' => '11:00', 'end_zone' => 'America/Los_Angeles'])->assertCreated();
    }

    public function test_the_home_page_leads_to_the_trips(): void
    {
        $this->get('/')->assertOk()->assertSee('lined up');
        $this->actingAs(User::factory()->create())->get('/')->assertRedirect('/trips');
    }
}
