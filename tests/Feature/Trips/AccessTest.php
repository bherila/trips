<?php

namespace Tests\Feature\Trips;

use App\Api\V1\Scopes;
use App\Domain\Access\Role;
use App\Domain\Mail\EmailStatus;
use App\Models\Comment;
use App\Models\ForwardedEmail;
use App\Models\Membership;
use App\Models\Plan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Laravel\Passport\Passport;
use Tests\TestCase;

final class AccessTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    /**
     * Every route that names a trip or something on it answers 404 to a stranger.
     * Reading the routes means a new one is covered, or fails here, without anyone remembering to add it.
     */
    public function test_a_stranger_gets_a_404_from_every_route(): void
    {
        $c = $this->christmas();
        $comment = Comment::query()->create(['trip_id' => $c['trip']->id, 'author_id' => $c['benjamin']->id, 'body' => 'Hi']);
        $membership = Membership::query()->where('user_id', $c['mary']->id)->firstOrFail();
        $email = ForwardedEmail::query()->create(['trip_id' => $c['trip']->id, 'source_key' => str_repeat('a', 64), 'from_address' => 'x@example.test', 'subject' => 'Hi', 'status' => EmailStatus::Held]);
        $ids = ['trip' => $c['trip']->id, 'traveler' => $c['travelers']['mary']->id, 'plan' => $c['flight']->id, 'membership' => $membership->id, 'comment' => $comment->id, 'email' => $email->id];
        // Valid input for every action, so none is saved by its validation.
        $input = $this->planInput([
            'traveler' => 'X', 'starts_on' => '2026-12-20', 'ends_on' => '2026-12-21', 'email' => 'x@example.test', 'role' => 'viewer', 'body' => 'Hello',
            'name' => 'X', 'plan_id' => $c['flight']->id, 'edge' => 'end', 'on' => false, 'bookings' => [$this->planInput()], 'plans' => [$this->planInput()],
        ]);

        $checked = 0;
        foreach (Route::getRoutes()->getRoutes() as $route) {
            if (array_diff($route->parameterNames(), array_keys($ids)) !== [] || $route->parameterNames() === []) {
                continue;
            }
            $method = $route->methods()[0];
            $url = (string) preg_replace_callback('/\{(\w+)\}/', fn (array $m): string => (string) $ids[$m[1]], $route->uri());
            // AI apps come with a token; everyone else with a session.
            if (str_starts_with($route->uri(), 'api/')) {
                $this->withToken('test');
                Passport::actingAs($this->stranger(), Scopes::rest());
            } else {
                $this->actingAs($this->stranger(), 'web');
            }
            $this->json($method, '/'.$url, $method === 'GET' ? [] : $input)->assertNotFound();
            // Nor does a complaint about the input say that it exists.
            $this->json($method, '/'.$url)->assertNotFound();
            $checked++;
        }
        self::assertGreaterThanOrEqual(32, $checked);
        self::assertSame(7, Plan::query()->count());
    }

    public function test_a_guest_is_sent_away(): void
    {
        $c = $this->christmas();
        $this->get("/trips/{$c['trip']->id}")->assertRedirect();
        $this->getJson("/trips/{$c['trip']->id}")->assertUnauthorized();
    }

    public function test_a_viewer_reads_and_comments_but_changes_nothing(): void
    {
        $c = $this->christmas();
        $trip = $c['trip'];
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
        $trip = $c['trip'];
        $editor = $this->person('Editor');
        $this->share($trip, $editor, Role::Editor);
        $this->actingAs($editor);

        $this->postJson("/trips/{$trip->id}/plans", $this->planInput())->assertCreated();
        $this->putJson("/trips/{$trip->id}", ['title' => 'New name', 'starts_on' => '2026-12-23', 'ends_on' => '2026-12-27', 'show_confirmations' => true])->assertOk();
        self::assertSame('New name', $trip->refresh()->title);
        self::assertFalse($trip->show_confirmations);
        $this->deleteJson("/trips/{$trip->id}")->assertForbidden();
    }

    /** The privacy rule, on the whole trip and on one traveler's list. */
    public function test_confirmation_numbers_and_prices_are_hidden_from_viewers_until_the_owner_shows_them(): void
    {
        $c = $this->christmas();
        $trip = $c['trip'];
        $viewer = $this->person('Viewer');
        $this->share($trip, $viewer);

        $pages = ["/trips/{$trip->id}", "/trips/{$trip->id}?traveler={$c['travelers']['benjamin']->id}"];
        foreach ($pages as $url) {
            $this->actingAs($viewer)->get($url)->assertOk()->assertSee('United 1234')->assertDontSee('BEN123')->assertDontSee('412.00')->assertDontSee('41200')->assertDontSee('KATH99')->assertDontSee('SHOW1');
        }
        $this->actingAs($c['mary'])->get($pages[0])->assertSee('BEN123')->assertSee('412.00 USD');

        $trip->update(['show_confirmations' => true]);
        foreach ($pages as $url) {
            $this->actingAs($viewer)->get($url)->assertSee('BEN123')->assertDontSee('412.00');
        }
        self::assertStringNotContainsString('BEN123', (string) Plan::query()->toBase()->where('id', $c['flight']->id)->value('confirmation'), 'It is encrypted at rest.');
    }

    public function test_people_delete_their_own_comments_and_the_owner_any(): void
    {
        $c = $this->christmas();
        $base = "/trips/{$c['trip']->id}/comments";
        $first = $this->actingAs($c['mary'])->postJson($base, ['body' => 'One'])->json('id');
        $second = $this->postJson($base, ['body' => 'Two'])->json('id');

        $this->actingAs($c['katherine'])->deleteJson("/comments/{$first}")->assertForbidden();
        $this->actingAs($c['mary'])->deleteJson("/comments/{$first}")->assertNoContent();
        $this->actingAs($c['benjamin'])->deleteJson("/comments/{$second}")->assertNoContent();
    }

    public function test_editors_say_who_is_going_and_viewers_do_not(): void
    {
        $c = $this->christmas();
        $viewer = $this->person('Viewer');
        $membership = $this->share($c['trip'], $viewer);
        $url = "/trips/{$c['trip']->id}/travelers";
        $this->actingAs($viewer)->postJson($url, ['name' => 'Me'])->assertForbidden();
        $this->deleteJson("/travelers/{$c['travelers']['mary']->id}")->assertForbidden();

        $this->actingAs($c['mary'])->postJson($url, ['name' => 'Viewer', 'membership_id' => $membership->id])->assertCreated();
        $this->postJson($url, ['name' => 'Twice', 'membership_id' => $membership->id])->assertJsonValidationErrors('name');
        $elsewhere = $this->trip($viewer)->memberships()->value('id');
        $this->postJson($url, ['name' => 'Other trip', 'membership_id' => $elsewhere])->assertJsonValidationErrors('name');
    }

    private function stranger(): User
    {
        return User::query()->where('email', 'stranger@example.test')->first() ?? $this->person('Stranger');
    }
}
