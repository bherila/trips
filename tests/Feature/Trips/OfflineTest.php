<?php

namespace Tests\Feature\Trips;

use App\Domain\Access\Role;
use App\Domain\Plans\PlanKind;
use App\Domain\Plans\PlanVersion;
use App\Models\Comment;
use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** What the server does for a browser without a connection (docs/OFFLINE.md). */
class OfflineTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    public function test_a_person_learns_which_trips_to_keep_and_nobody_elses(): void
    {
        [$mary, $jack] = [$this->person('Mary'), $this->person('Jack')];
        $day = fn (int $days): string => now()->addDays($days)->format('Y-m-d');
        $over = $this->trip($mary, $day(-20), $day(-10));
        $now = $this->trip($mary, $day(-1), $day(2));
        $shared = $this->trip($jack, $day(5), $day(9));
        $this->share($shared, $mary, Role::Viewer);
        $this->trip($jack, $day(1), $day(2));

        $state = $this->actingAs($mary)->getJson('/offline/state')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json();
        self::assertSame((string) $mary->id, $state['user']);
        self::assertNotEmpty($state['csrf']);
        self::assertEqualsCanonicalizing([$over->id, $now->id, $shared->id], $state['trips']);
        self::assertEqualsCanonicalizing([$now->id, $shared->id], $state['current']);
    }

    public function test_a_guest_gets_the_worker_and_the_offline_page_but_no_state(): void
    {
        $this->getJson('/offline/state')->assertUnauthorized();
        $worker = $this->get('/sw.js')->assertOk()->assertHeader('Content-Type', 'text/javascript; charset=utf-8');
        self::assertStringContainsString('no-cache', (string) $worker->headers->get('Cache-Control'));
        $this->get('/offline')->assertOk()->assertSee('offline')->assertSee('<meta name="trips-page" content="1">', false);
    }

    public function test_the_offline_page_says_nothing_about_who_is_signed_in(): void
    {
        $page = (string) $this->actingAs($this->person('Mary'))->get('/offline')->assertOk()->getContent();
        self::assertStringNotContainsString('data-authenticated', $page);
        self::assertStringContainsString('name="csrf-token" content=""', $page);
    }

    public function test_a_plan_sent_twice_is_added_once(): void
    {
        $c = $this->christmas();
        $input = $this->planInput(['title' => 'Skating', 'kind' => 'event']) + ['id' => strtolower((string) Str::ulid())];
        $before = $c['trip']->plans()->count();

        $first = $this->actingAs($c['mary'])->postJson("/trips/{$c['trip']->id}/plans", $input)->assertCreated()->assertJsonPath('id', $input['id'])->json();
        $this->postJson("/trips/{$c['trip']->id}/plans", $input)->assertCreated()->assertExactJson($first);
        self::assertSame($before + 1, $c['trip']->plans()->count());

        // The id of a plan on another trip says nothing about it.
        $other = $this->trip($c['mary']);
        $this->postJson("/trips/{$other->id}/plans", $input)->assertJsonValidationErrors('id');
        $this->postJson("/trips/{$other->id}/plans", ['id' => 'mine'] + $input)->assertJsonValidationErrors('id');
    }

    public function test_a_change_is_refused_when_someone_else_changed_the_plan_first(): void
    {
        $c = $this->christmas();
        $plan = $this->plan($c['trip'], PlanKind::Event, 'Dinner', '2026-12-24 18:00');
        $seen = PlanVersion::of($plan->load('travelers'));
        $input = $this->planInput(['kind' => 'event', 'title' => 'Dinner', 'start_date' => '2026-12-24', 'start_time' => '18:00']);

        $theirs = $this->actingAs($c['benjamin'])->putJson("/plans/{$plan->id}", ['notes' => 'Bring wine', 'version' => $seen] + $input)->assertOk()->json('version');
        self::assertNotSame($seen, $theirs);
        $this->actingAs($c['mary'])->putJson("/plans/{$plan->id}", ['title' => 'Late dinner', 'version' => $seen] + $input)
            ->assertConflict()->assertJsonPath('version', $theirs)->assertJsonPath('plan.notes', 'Bring wine');
        self::assertSame('Dinner', $plan->refresh()->title);
        $this->deleteJson("/plans/{$plan->id}", ['version' => $seen])->assertConflict();
        self::assertTrue($plan->exists());

        // With the version of now, or without one, it is saved.
        $this->putJson("/plans/{$plan->id}", ['title' => 'Late dinner', 'version' => $theirs] + $input)->assertOk();
        $this->putJson("/plans/{$plan->id}", ['title' => 'Dinner'] + $input)->assertOk();
        $this->deleteJson("/plans/{$plan->id}", ['version' => PlanVersion::of($plan->refresh()->load('travelers'))])->assertNoContent();
        self::assertNull(Plan::query()->find($plan->id));
    }

    public function test_the_version_covers_who_a_plan_is_for(): void
    {
        $c = $this->christmas();
        $plan = $this->plan($c['trip'], PlanKind::Event, 'Dinner', '2026-12-24 18:00');
        $before = PlanVersion::of($plan->load('travelers'));
        $plan->travelers()->sync([$c['travelers']['katherine']->id]);

        self::assertNotSame($before, PlanVersion::of($plan->load('travelers')));
    }

    /** It is made from the confirmation number and price, which a viewer may not see. */
    public function test_only_someone_who_can_change_a_plan_gets_its_version(): void
    {
        $c = $this->christmas();
        $viewer = $this->person('Aunt');
        $this->share($c['trip'], $viewer, Role::Viewer);

        self::assertNotContains(null, array_column($this->itinerary($c['mary'], $c['trip'])['items'], 'version'));
        self::assertSame([null], array_values(array_unique(array_column($this->itinerary($viewer, $c['trip'])['items'], 'version'))));
    }

    public function test_a_comment_sent_twice_is_posted_once(): void
    {
        $c = $this->christmas();
        $input = ['body' => 'Landed!', 'id' => strtolower((string) Str::ulid())];

        $first = $this->actingAs($c['mary'])->postJson("/trips/{$c['trip']->id}/comments", $input)->assertCreated()->json('id');
        $this->postJson("/trips/{$c['trip']->id}/comments", $input)->assertCreated()->assertJsonPath('id', $first);
        // Someone else's browser cannot get at it by using the same id.
        $this->actingAs($c['benjamin'])->postJson("/trips/{$c['trip']->id}/comments", ['body' => 'Mine'] + $input)->assertCreated()->assertJsonPath('body', 'Mine');
        self::assertSame(2, Comment::query()->count());
    }
}
