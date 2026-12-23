<?php

namespace Tests\Feature\Trips;

use App\Domain\Access\Role;
use App\Domain\Mail\EmailStatus;
use App\Domain\Plans\PlanKind;
use App\Models\Comment;
use App\Models\ForwardedEmail;
use App\Models\Membership;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

final class AccessTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    /**
     * Every route that names a trip, merged trip, plan, member or comment answers 404 to a stranger.
     * Reading the routes means a new one is covered, or fails here, without anyone remembering to add it.
     */
    public function test_a_stranger_gets_a_404_from_every_route(): void
    {
        $c = $this->christmas();
        $comment = Comment::query()->create(['commentable_type' => 'trip', 'commentable_id' => $c['trips']['benjamin']->id, 'author_id' => $c['benjamin']->id, 'body' => 'Hi']);
        $membership = Membership::query()->where('user_id', $c['mary']->id)->where('shareable_type', 'merged')->firstOrFail();
        $email = ForwardedEmail::query()->create(['trip_id' => $c['trips']['benjamin']->id, 'source_key' => str_repeat('a', 64), 'from_address' => 'x@example.test', 'subject' => 'Hi', 'status' => EmailStatus::Held]);
        $ids = ['trip' => $c['trips']['benjamin']->id, 'merged' => $c['merged']->id, 'plan' => $c['flight']->id, 'membership' => $membership->id, 'comment' => $comment->id, 'email' => $email->id];
        // Valid input for every action, so none is saved by its validation.
        $input = $this->planInput([
            'traveler' => 'X', 'starts_on' => '2026-12-20', 'ends_on' => '2026-12-21', 'email' => 'x@example.test', 'role' => 'viewer', 'body' => 'Hello',
            'trip_id' => $c['trips']['benjamin']->id, 'plan_id' => $c['flight']->id, 'edge' => 'end',
        ]);

        $checked = 0;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (array_diff($route->parameterNames(), array_keys($ids)) !== [] || $route->parameterNames() === []) {
                continue;
            }
            $method = $route->methods()[0];
            $url = (string) preg_replace_callback('/\{(\w+)\}/', fn (array $m): string => (string) $ids[$m[1]], $route->uri());
            $this->actingAs($this->stranger())->json($method, '/'.$url, $method === 'GET' ? [] : $input)->assertNotFound();
            // Nor does a complaint about the input say that it exists.
            $this->json($method, '/'.$url)->assertNotFound();
            $checked++;
        }
        self::assertGreaterThanOrEqual(26, $checked);
        self::assertSame(7, Plan::query()->count());
    }

    public function test_a_guest_is_sent_away(): void
    {
        $c = $this->christmas();
        $this->get("/trips/{$c['trips']['benjamin']->id}")->assertRedirect();
        $this->getJson("/merged/{$c['merged']->id}")->assertUnauthorized();
    }

    public function test_a_viewer_reads_and_comments_but_changes_nothing(): void
    {
        $c = $this->christmas();
        $trip = $c['trips']['benjamin'];
        $viewer = $this->person('Viewer');
        $this->share($trip, $viewer);
        $this->actingAs($viewer);

        $this->get("/trips/{$trip->id}")->assertOk()->assertDontSee('data-action="add-plan"', false);
        $this->postJson("/trips/{$trip->id}/comments", ['body' => 'See you soon'])->assertCreated();
        $this->postJson("/trips/{$trip->id}/plans", $this->planInput())->assertForbidden();
        $this->putJson("/plans/{$c['flight']->id}", $this->planInput())->assertForbidden();
        $this->deleteJson("/plans/{$c['flight']->id}")->assertForbidden();
        $this->postJson("/trips/{$trip->id}/members", ['email' => 'a@example.test', 'role' => 'viewer'])->assertForbidden();
        $this->deleteJson("/trips/{$trip->id}")->assertForbidden();
    }

    public function test_an_editor_changes_plans_but_not_who_sees_what(): void
    {
        $c = $this->christmas();
        $trip = $c['trips']['benjamin'];
        $editor = $this->person('Editor');
        $this->share($trip, $editor, Role::Editor);
        $this->actingAs($editor);

        $this->postJson("/trips/{$trip->id}/plans", $this->planInput())->assertCreated();
        $this->putJson("/trips/{$trip->id}", ['title' => 'New name', 'traveler' => 'Ben', 'starts_on' => '2026-12-23', 'ends_on' => '2026-12-27', 'show_confirmations' => true])->assertOk();
        self::assertSame('New name', $trip->refresh()->title);
        self::assertFalse($trip->show_confirmations);
        $this->deleteJson("/trips/{$trip->id}")->assertForbidden();
    }

    /** The privacy rule: through a share, a merged trip, or the traveler's own page. */
    public function test_confirmation_numbers_and_prices_are_hidden_until_the_owner_shows_them(): void
    {
        $c = $this->christmas();
        $trip = $c['trips']['benjamin'];
        $viewer = $this->person('Viewer');
        $this->share($trip, $viewer);

        $pages = [[$viewer, "/trips/{$trip->id}"], [$c['mary'], "/trips/{$trip->id}"], [$c['mary'], "/merged/{$c['merged']->id}"]];
        foreach ($pages as [$user, $url]) {
            $this->actingAs($user)->get($url)->assertOk()->assertSee('United 1234')->assertDontSee('BEN123')->assertDontSee('412.00')->assertDontSee('41200')->assertDontSee('KATH99')->assertDontSee('SHOW1');
        }
        $this->actingAs($c['benjamin'])->get("/merged/{$c['merged']->id}")->assertSee('BEN123')->assertSee('412.00 USD')->assertDontSee('KATH99');

        $trip->update(['show_confirmations' => true]);
        foreach ($pages as [$user, $url]) {
            $this->actingAs($user)->get($url)->assertSee('BEN123')->assertDontSee('412.00');
        }
        self::assertStringNotContainsString('BEN123', (string) Plan::query()->toBase()->where('id', $c['flight']->id)->value('confirmation'), 'It is encrypted at rest.');
    }

    public function test_a_trips_comments_stay_with_the_people_it_was_shared_with(): void
    {
        $c = $this->christmas();
        $trip = $c['trips']['benjamin'];
        $this->actingAs($c['benjamin'])->postJson("/trips/{$trip->id}/comments", ['body' => 'Surprise for Mary'])->assertCreated();

        $this->actingAs($c['mary'])->get("/trips/{$trip->id}")->assertOk()->assertDontSee('Surprise for Mary');
        $this->postJson("/trips/{$trip->id}/comments", ['body' => 'Hi'])->assertForbidden();
        $this->getJson("/trips/{$trip->id}/members")->assertForbidden();
    }

    public function test_people_delete_their_own_comments_and_the_owner_any(): void
    {
        $c = $this->christmas();
        $base = "/merged/{$c['merged']->id}/comments";
        $first = $this->actingAs($c['mary'])->postJson($base, ['body' => 'One'])->json('id');
        $second = $this->postJson($base, ['body' => 'Two'])->json('id');

        $this->actingAs($c['katherine'])->deleteJson("/comments/{$first}")->assertForbidden();
        $this->actingAs($c['mary'])->deleteJson("/comments/{$first}")->assertNoContent();
        $this->actingAs($c['benjamin'])->deleteJson("/comments/{$second}")->assertNoContent();
    }

    public function test_only_a_trips_owner_can_add_it_and_removal_keeps_the_trip(): void
    {
        $c = $this->christmas();
        $friend = $this->person('Friend');
        $theirs = $this->trip($friend);
        $url = "/merged/{$c['merged']->id}/trips";
        $this->share($theirs, $c['mary'], Role::Editor);
        $this->actingAs($c['mary'])->postJson($url, ['trip_id' => $theirs->id])->assertForbidden();

        $this->share($c['merged'], $friend);
        $this->actingAs($friend)->postJson($url, ['trip_id' => $theirs->id])->assertCreated();
        $this->deleteJson("{$url}/{$c['trips']['mary']->id}")->assertForbidden();

        $onlyFriend = $this->plan($c['merged'], PlanKind::Event, 'Dentist', '2026-12-22 09:00');
        $onlyFriend->travelers()->sync([$theirs->id]);
        $this->actingAs($c['benjamin'])->deleteJson("{$url}/{$theirs->id}")->assertNoContent();
        self::assertModelExists($theirs);
        self::assertModelMissing($onlyFriend);
    }

    private function stranger(): User
    {
        return User::query()->where('email', 'stranger@example.test')->first() ?? $this->person('Stranger');
    }
}
