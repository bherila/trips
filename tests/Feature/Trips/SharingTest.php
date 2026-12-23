<?php

namespace Tests\Feature\Trips;

use App\Domain\Access\Sharing;
use App\Mail\SharedWithYouMail;
use App\Models\Membership;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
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
            ->assertCreated()->assertJson(['name' => 'Mary', 'pending' => false]);
        Mail::assertQueued(SharedWithYouMail::class, fn (SharedWithYouMail $m): bool => $m->hasTo('mary@example.test') && str_contains($m->render(), route('trips.show', $trip)));
        $this->actingAs($mary)->get("/trips/{$trip->id}")->assertOk();
        $this->get('/trips')->assertOk()->assertSee('Shared by Benjamin');
        $this->actingAs($owner)->postJson("/trips/{$trip->id}/members", ['email' => 'mary@example.test', 'role' => 'editor'])->assertJsonValidationErrors('email');
    }

    public function test_someone_new_joins_when_they_sign_in_with_that_address(): void
    {
        $owner = $this->person('Benjamin');
        $trip = $this->trip($owner);
        $this->actingAs($owner)->postJson("/trips/{$trip->id}/members", ['email' => 'katherine@example.test', 'role' => 'editor'])->assertCreated()->assertJson(['pending' => true]);

        $katherine = $this->person('Katherine');
        $this->actingAs($katherine)->get("/trips/{$trip->id}")->assertNotFound();
        self::assertSame(1, app(Sharing::class)->applyPending($katherine, 'Katherine@Example.test'));
        $this->get("/trips/{$trip->id}")->assertOk()->assertSee('data-action="add-plan"', false);
    }

    public function test_the_owner_changes_and_removes_people_and_people_can_leave(): void
    {
        $c = $this->christmas();
        $mary = Membership::query()->where('user_id', $c['mary']->id)->where('shareable_type', 'merged')->firstOrFail();
        $owner = Membership::query()->where('user_id', $c['benjamin']->id)->where('shareable_type', 'merged')->firstOrFail();

        $this->actingAs($c['katherine'])->putJson("/members/{$mary->id}", ['role' => 'editor'])->assertForbidden();
        $this->deleteJson("/members/{$mary->id}")->assertForbidden();
        $this->actingAs($c['benjamin'])->putJson("/members/{$mary->id}", ['role' => 'editor'])->assertOk()->assertJson(['role' => 'editor']);
        $this->deleteJson("/members/{$owner->id}")->assertJsonValidationErrors('member');

        // Leaving takes your own trip out of the merged trip.
        $this->actingAs($c['mary'])->deleteJson("/members/{$mary->id}")->assertNoContent();
        self::assertFalse($c['merged']->trips()->whereKey($c['trips']['mary']->id)->exists());
        $this->get("/merged/{$c['merged']->id}")->assertNotFound();
    }

    public function test_addresses_are_for_the_owner(): void
    {
        $c = $this->christmas();
        $url = "/merged/{$c['merged']->id}/members";
        $this->actingAs($c['mary'])->getJson($url)->assertOk()->assertDontSee('@example.test')->assertJsonPath('suggestions', []);
        $this->actingAs($c['benjamin'])->getJson($url)->assertOk()->assertSee('mary@example.test')->assertJsonCount(2, 'suggestions');
    }

    public function test_creating_and_deleting(): void
    {
        $user = $this->person('Benjamin');
        $this->actingAs($user);
        $url = $this->postJson('/trips', ['title' => 'Christmas', 'traveler' => 'Benjamin', 'starts_on' => '2026-12-23', 'ends_on' => '2026-12-27'])->assertCreated()->json('url');
        $this->get($url)->assertOk()->assertSee('Christmas');
        $trip = Trip::query()->firstOrFail();
        $merged = $this->postJson('/merged', ['title' => 'Family', 'trips' => [$trip->id]])->assertCreated()->json('url');
        $this->get($merged)->assertOk()->assertSee('Benjamin');

        $this->deleteJson("/trips/{$trip->id}")->assertNoContent();
        self::assertSame(1, Membership::query()->count(), 'Only the merged trip still has a member.');
        $this->get($merged)->assertOk()->assertSee('No trips here yet');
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
        $post(['price_cents' => 100])->assertJsonValidationErrors('currency');
        $post(['kind' => 'ride', 'travelers' => [$other->id]])->assertJsonValidationErrors('travelers');
        // Across the date line a flight lands, by the clock, before it leaves.
        $post(['kind' => 'flight', 'start_zone' => 'Asia/Tokyo', 'end_date' => '2026-12-24', 'end_time' => '11:00', 'end_zone' => 'America/Los_Angeles'])->assertCreated();
    }

    public function test_the_home_page_leads_to_the_trips(): void
    {
        $this->get('/')->assertOk()->assertSee('lined up');
        $this->actingAs(User::factory()->create())->get('/')->assertRedirect('/trips');
    }
}
