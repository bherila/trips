<?php

namespace Tests\Feature\Trips;

use App\Domain\Access\Role;
use App\Domain\Plans\PlanKind;
use App\Models\Plan;
use App\Models\Trip;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/**
 * Who gets people to their flights and from them. In the family Christmas Benjamin has no ride
 * from EWR (the end of his flight there) nor back to it (the start of his flight home).
 */
final class RidesTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    /** @return array<string, array<string, mixed>|null> each place for a ride as this person sees it, by its text */
    private function slots(User $user, Trip $trip): array
    {
        return collect($this->itinerary($user, $trip)['slots'])
            ->mapWithKeys(fn (array $slot): array => ["{$slot['who']}: {$slot['text']}" => $slot['ride']])->all();
    }

    /**
     * @param  array<string, mixed>  $more
     * @return TestResponse<Response>
     */
    private function choose(Plan $flight, string $edge, string $choice, array $more = []): TestResponse
    {
        return $this->putJson("/trips/{$flight->trip_id}/rides", $more + ['plan_id' => $flight->id, 'edge' => $edge, 'choice' => $choice]);
    }

    private function ride(Plan $flight, string $edge = 'end'): Plan
    {
        return Plan::query()->where('follows_plan_id', $flight->id)->where('follows_edge', $edge)->sole();
    }

    /** @return array{string|null, string|null} how a ride is arranged and by which route, as its dialog opens */
    private function arranged(User $user, Trip $trip, Plan $ride): array
    {
        $item = collect($this->itinerary($user, $trip)['items'])->firstWhere('plan.id', $ride->id);

        return [$item['ride']['choice'] ?? null, $item['ride']['route'] ?? null];
    }

    /** @return list<string> */
    private function on(Plan $plan): array
    {
        return array_values($plan->travelers()->pluck('name')->sort()->all());
    }

    public function test_there_is_a_place_for_a_ride_before_and_after_each_flight(): void
    {
        $c = $this->christmas();
        self::assertSame([
            'Katherine: Add ride to DEN',
            'Benjamin: Add ride to SFO', 'Benjamin: Add ride from EWR',
            'Benjamin: Add ride to EWR', 'Benjamin: Add ride from SFO',
        ], array_keys($this->slots($c['mary'], $c['trip'])), 'Mary already picks Katherine up.');
        // Only the ends where the trip is are worth a warning: nobody there can help at home.
        self::assertSame(['Benjamin has no ride from EWR on Wednesday, Dec 23.', 'Benjamin has no ride to EWR on Sunday, Dec 27.'], array_column($this->itinerary($c['mary'], $c['trip'])['gaps'], 'message'));

        $guest = $this->person('Guest');
        $this->share($c['trip'], $guest);
        self::assertSame(['Benjamin: No ride yet from EWR' => null, 'Benjamin: No ride yet to EWR' => null], $this->slots($guest, $c['trip']));
        $this->actingAs($guest)->get("/trips/{$c['trip']->id}")->assertOk()->assertSee('No ride yet from EWR')->assertDontSee('Add ride');
        $this->choose($c['flight'], 'end', 'none')->assertForbidden();
        $this->actingAs($c['mary'])->get("/trips/{$c['trip']->id}")->assertOk()->assertSee('Add ride from EWR');
    }

    public function test_a_connection_has_no_place_for_a_ride_and_a_trip_alone_does(): void
    {
        $benjamin = $this->person('Benjamin');
        $trip = $this->trip($benjamin);
        $this->plan($trip, PlanKind::Flight, 'First', '2026-12-20 06:00', '2026-12-20 09:00', more: ['start_place' => 'SFO', 'end_place' => 'ORD']);
        $this->plan($trip, PlanKind::Flight, 'Second', '2026-12-20 10:30', '2026-12-20 13:00', more: ['start_place' => 'ORD', 'end_place' => 'EWR']);
        self::assertSame(['Benjamin: Add ride to SFO', 'Benjamin: Add ride from EWR'], array_keys($this->slots($benjamin, $trip)));
        self::assertSame([], $this->itinerary($benjamin, $trip)['gaps']);
        $this->actingAs($benjamin)->get("/trips/{$trip->id}")->assertOk()->assertSee('Add ride from EWR')->assertDontSee('ride from ORD')->assertDontSee('ride to ORD');
    }

    public function test_a_traveler_says_who_picks_them_up(): void
    {
        $c = $this->christmas();
        $this->actingAs($c['benjamin']);
        $this->choose($c['flight'], 'end', 'driver', ['driver_id' => $c['travelers']['mary']->id])->assertOk();
        $ride = $this->ride($c['flight']);
        self::assertSame(['Mary picks up Benjamin', null, ['Benjamin', 'Mary'], '2026-12-23 16:50'], [$ride->title, $ride->provider, $this->on($ride), $ride->starts_local->format('Y-m-d H:i')]);
        self::assertArrayNotHasKey('Benjamin: Add ride from EWR', $this->slots($c['benjamin'], $c['trip']));

        $home = Plan::query()->where('title', 'United 1235')->sole();
        $this->choose($home, 'start', 'driver', ['driver_id' => $c['travelers']['katherine']->id])->assertOk();
        self::assertSame(['Katherine drives Benjamin to EWR', '2026-12-27 14:15'], [$this->ride($home, 'start')->title, $this->ride($home, 'start')->starts_local->format('Y-m-d H:i')]);

        // Someone else instead: the same ride, with the notes it had.
        $ride->update(['notes' => 'Terminal C']);
        $this->choose($c['flight'], 'end', 'other', ['ride_id' => $ride->id, 'driver_name' => 'Uncle Bob'])->assertOk();
        self::assertSame(['Uncle Bob picks up Benjamin', 'Uncle Bob', 'Terminal C', ['Benjamin']], [$ride->refresh()->title, $ride->provider, $ride->notes, $this->on($ride)]);
        $this->choose($c['flight'], 'end', 'rideshare', ['ride_id' => $ride->id])->assertOk();
        self::assertSame(['Rideshare for Benjamin from EWR', ['Benjamin']], [$ride->refresh()->title, $this->on($ride)]);
        self::assertSame([], $this->itinerary($c['mary'], $c['trip'])['gaps']);

        $transit = ['ride_id' => $ride->id, 'route' => 'AirTrain, then NJ Transit'];
        $this->choose($c['flight'], 'end', 'transit', $transit)->assertOk();
        self::assertSame(['Public transit for Benjamin from EWR', 'Public transit: AirTrain, then NJ Transit', 'Terminal C', ['Benjamin']], [$ride->refresh()->title, $ride->provider, $ride->notes, $this->on($ride)]);
        self::assertSame(['transit', 'AirTrain, then NJ Transit'], $this->arranged($c['benjamin'], $c['trip'], $ride));
        $this->choose($c['flight'], 'end', 'transit', ['route' => str_repeat('x', 65)] + $transit)->assertJsonValidationErrors('route');
        $this->choose($c['flight'], 'end', 'transit', ['route' => null] + $transit)->assertOk();
        self::assertSame('Public transit', $ride->refresh()->provider);
        self::assertSame(['transit', null], $this->arranged($c['benjamin'], $c['trip'], $ride));

        $this->choose($c['flight'], 'end', 'open', ['ride_id' => $ride->id])->assertOk();
        self::assertModelMissing($ride);
        self::assertArrayHasKey('Benjamin: Add ride from EWR', $this->slots($c['benjamin'], $c['trip']));
    }

    public function test_no_ride_needed_can_be_undone(): void
    {
        $c = $this->christmas();
        $this->actingAs($c['benjamin']);
        $this->choose($c['flight'], 'end', 'none')->assertOk();
        self::assertSame('none', $this->slots($c['mary'], $c['trip'])['Benjamin: No ride needed from EWR']['choice'] ?? null);
        self::assertArrayHasKey('Benjamin: Add ride to SFO', $this->slots($c['mary'], $c['trip']), 'The other end is its own question.');
        self::assertCount(1, $this->itinerary($c['mary'], $c['trip'])['gaps']);

        $this->choose($c['flight'], 'end', 'driver', ['driver_id' => $c['travelers']['mary']->id])->assertOk();
        $this->choose($c['flight'], 'end', 'none', ['ride_id' => $this->ride($c['flight'])->id])->assertOk();
        self::assertSame(0, Plan::query()->where('follows_plan_id', $c['flight']->id)->count());
        $this->choose($c['flight'], 'end', 'open')->assertOk();
        self::assertCount(2, $this->itinerary($c['mary'], $c['trip'])['gaps']);
    }

    public function test_the_old_answer_moves_to_the_end_it_was_about(): void
    {
        $c = $this->christmas();
        $home = Plan::query()->where('title', 'United 1235')->sole();
        Plan::query()->whereKey([$c['flight']->id, $home->id])->toBase()->update(['ride_not_needed' => true]);
        $migration = require database_path('migrations/2026_12_26_000000_say_which_end_needs_no_ride.php');
        $migration->down();
        $migration->up();
        self::assertSame([false, true], [$c['flight']->refresh()->no_ride_before, $c['flight']->no_ride_after]);
        self::assertSame([true, false], [$home->refresh()->no_ride_before, $home->no_ride_after]);
    }

    public function test_people_on_one_flight_share_a_ride_and_none_is_missing_when_everyone_is_on_it(): void
    {
        $c = $this->christmas();
        $c['flight']->travelers()->attach($this->travels($c['trip'], 'Junior')->id);
        self::assertSame('Benjamin and Junior have no ride from EWR on Wednesday, Dec 23.', $this->itinerary($c['mary'], $c['trip'])['gaps'][0]['message']);
        $this->actingAs($c['mary']);
        $this->choose($c['flight'], 'end', 'driver', ['driver_id' => $c['travelers']['mary']->id])->assertOk();
        self::assertSame('Mary picks up Benjamin and Junior', $this->ride($c['flight'])->title);

        // Everyone is on this flight, so nobody can drive, but a rideshare still can.
        $parent = $this->person('Parent');
        $family = $this->trip($parent);
        $this->travels($family, 'Child');
        $flight = $this->plan($family, PlanKind::Flight, 'Out', '2026-12-20 09:00', '2026-12-20 12:00');
        self::assertSame([], $this->itinerary($parent, $family)['gaps']);
        $slot = $this->slots($parent, $family)['Parent and Child: Add ride from the airport'] ?? [];
        self::assertSame([], $slot['drivers'] ?? null);
        $this->actingAs($parent);
        $this->choose($flight, 'end', 'driver', ['driver_id' => $family->travelers()->firstOrFail()->id])->assertJsonValidationErrors('plan');
        $this->choose($flight, 'end', 'rideshare')->assertOk();
        self::assertSame(['Child', 'Parent'], $this->on($this->ride($flight)));
    }

    public function test_a_ride_moves_with_its_flight_until_someone_picks_a_time(): void
    {
        $c = $this->christmas();
        $this->actingAs($c['mary']);
        $this->choose($c['flight'], 'end', 'driver', ['driver_id' => $c['travelers']['mary']->id])->assertOk();
        $ride = $this->ride($c['flight']);
        $flight = fn (string $arrives, ?string $time): array => $this->planInput(['kind' => 'flight', 'title' => 'United 1234', 'start_date' => '2026-12-23', 'start_time' => '08:00', 'start_zone' => 'America/Los_Angeles', 'end_date' => $arrives, 'end_time' => $time, 'end_zone' => 'America/New_York']);

        // Delayed past midnight: the ride follows onto the next day.
        $this->actingAs($c['benjamin'])->putJson("/plans/{$c['flight']->id}", $flight('2026-12-24', '00:10'))->assertOk();
        self::assertSame('2026-12-24 00:35', $ride->refresh()->starts_local->format('Y-m-d H:i'));

        // Losing the arrival time says nothing about when to be there.
        $this->putJson("/plans/{$c['flight']->id}", $flight('2026-12-24', null))->assertOk();
        self::assertSame('2026-12-24 00:35', $ride->refresh()->starts_local->format('Y-m-d H:i'));

        // Known again, and earlier: 25 minutes after it, not a shift from the missing time.
        $this->putJson("/plans/{$c['flight']->id}", $flight('2026-12-23', '16:00'))->assertOk();
        self::assertSame('2026-12-23 16:25', $ride->refresh()->starts_local->format('Y-m-d H:i'));

        // With a time chosen by hand it is its driver's: not rewritten or deleted from here.
        $this->actingAs($c['mary'])->putJson("/plans/{$ride->id}", $this->planInput(['kind' => 'ride', 'title' => $ride->title, 'start_date' => '2026-12-23', 'start_time' => '17:30']))->assertOk();
        self::assertNull($ride->refresh()->follows_plan_id);
        $this->choose($c['flight'], 'end', 'none', ['ride_id' => $ride->id])->assertJsonValidationErrors(['plan' => 'by hand']);
        self::assertModelExists($ride);
    }

    public function test_a_flight_without_a_time_gives_its_ride_only_a_day_until_it_has_one(): void
    {
        $c = $this->christmas();
        $input = fn (?string $time): array => $this->planInput(['kind' => 'flight', 'title' => 'United 1234', 'start_date' => '2026-12-23', 'start_time' => null, 'start_zone' => 'America/Los_Angeles', 'end_date' => '2026-12-23', 'end_time' => $time, 'end_zone' => 'America/New_York']);
        $this->actingAs($c['benjamin'])->putJson("/plans/{$c['flight']->id}", $input(null))->assertOk();
        $this->choose($c['flight'], 'end', 'rideshare')->assertOk();
        $ride = $this->ride($c['flight']);
        self::assertSame([false, '2026-12-23 00:00'], [$ride->start_has_time, $ride->starts_local->format('Y-m-d H:i')]);

        $this->putJson("/plans/{$c['flight']->id}", $input('16:25'))->assertOk();
        self::assertSame([true, '2026-12-23 16:50'], [$ride->refresh()->start_has_time, $ride->starts_local->format('Y-m-d H:i')]);
    }

    public function test_a_ride_goes_to_the_new_day_of_a_flight_without_a_time(): void
    {
        $c = $this->christmas();
        $input = fn (string $day, ?string $time, bool $lands = true): array => $this->planInput(['kind' => 'flight', 'title' => 'United 1234', 'start_date' => $day, 'start_time' => null, 'start_zone' => 'America/Los_Angeles'] + ($lands ? ['end_date' => $day, 'end_time' => $time, 'end_zone' => 'America/New_York'] : []));
        $save = fn (array $input) => $this->putJson("/plans/{$c['flight']->id}", $input)->assertOk();
        $this->actingAs($c['benjamin']);
        $save($input('2026-12-23', null));
        $this->choose($c['flight'], 'end', 'rideshare')->assertOk();
        $ride = $this->ride($c['flight']);
        $now = fn (): array => [$ride->refresh()->start_has_time, $ride->starts_local->format('Y-m-d H:i'), $ride->follows_plan_id];

        $save($input('2026-12-22', null));
        self::assertSame([false, '2026-12-22 00:00', $c['flight']->id], $now());
        // The day the arrival is on when only the departure is known.
        $save($input('2026-12-21', null, false));
        self::assertSame([false, '2026-12-21 00:00', $c['flight']->id], $now());
        $save($input('2026-12-21', '16:25'));
        self::assertSame([true, '2026-12-21 16:50', $c['flight']->id], $now());
        // A new day without a time: the old time says nothing about it.
        $save($input('2026-12-24', null));
        self::assertSame([false, '2026-12-24 00:00', $c['flight']->id], $now());
        self::assertSame(1, Plan::query()->where('follows_plan_id', $c['flight']->id)->count());
    }

    public function test_an_older_dialog_does_not_undo_a_newer_answer(): void
    {
        $c = $this->christmas();
        $this->actingAs($c['mary']);
        $version = fn (): string => (string) (collect($this->itinerary($c['mary'], $c['trip'])['slots'])->first(fn (array $s): bool => $s['plan_id'] === $c['flight']->id && $s['edge'] === 'end')['ride']['version'] ?? '');
        $open = $version();
        $this->choose($c['flight'], 'end', 'none', ['version' => $open])->assertOk();
        $this->choose($c['flight'], 'end', 'rideshare', ['version' => $open])->assertJsonValidationErrors(['plan' => 'has changed']);
        self::assertTrue($c['flight']->refresh()->no_ride_after);
        $this->choose($c['flight'], 'end', 'driver', ['version' => $version(), 'driver_id' => $c['travelers']['mary']->id])->assertOk();

        // The ride stays the same one when its driver changes.
        $ride = $this->ride($c['flight']);
        $shown = collect($this->itinerary($c['mary'], $c['trip'])['items'])->firstWhere('plan.id', $ride->id)['ride']['version'] ?? '';
        $as = ['ride_id' => $ride->id, 'version' => $shown];
        $this->choose($c['flight'], 'end', 'driver', $as + ['driver_id' => $c['travelers']['katherine']->id])->assertOk();
        $this->choose($c['flight'], 'end', 'open', $as)->assertJsonValidationErrors(['plan' => 'has changed']);
        self::assertSame('Katherine picks up Benjamin', $ride->refresh()->title);
        $this->choose($c['flight'], 'end', 'open', ['version' => 'x'] + $as)->assertJsonValidationErrors('version');
    }

    public function test_only_people_and_rides_of_this_trip_and_moment_are_accepted(): void
    {
        $c = $this->christmas();
        $this->actingAs($c['mary']);
        $elsewhere = $this->trip($this->person('Friend'));
        $theirs = $this->plan($elsewhere, PlanKind::Flight, 'Theirs', '2026-12-20 09:00', '2026-12-20 12:00');
        $this->choose($c['flight'], 'end', 'driver', ['driver_id' => $elsewhere->travelers()->sole()->id])->assertJsonValidationErrors('driver_id');
        $this->choose($c['flight'], 'end', 'driver', ['driver_id' => $c['travelers']['benjamin']->id])->assertJsonValidationErrors(['plan' => 'is on it too']);
        $this->choose($c['flight'], 'end', 'other')->assertJsonValidationErrors(['driver_name' => 'Say who']);
        $this->putJson("/trips/{$c['trip']->id}/rides", ['plan_id' => $theirs->id, 'edge' => 'end', 'choice' => 'none'])->assertJsonValidationErrors('plan');
        self::assertFalse($theirs->refresh()->no_ride_after);

        // Two people answer at once: the second is told, and the first answer stays.
        $this->choose($c['flight'], 'end', 'driver', ['driver_id' => $c['travelers']['mary']->id])->assertOk();
        $this->choose($c['flight'], 'end', 'rideshare')->assertJsonValidationErrors(['plan' => 'has changed']);
        self::assertSame('Mary picks up Benjamin', $this->ride($c['flight'])->title);

        // A ride written by hand keeps its own form.
        $katherines = Plan::query()->where('title', 'United 567')->sole();
        $by = Plan::query()->where('title', 'Mary picks up Katherine')->sole();
        $this->choose($katherines, 'end', 'none', ['ride_id' => $by->id])->assertJsonValidationErrors(['plan' => 'by hand']);
        self::assertModelExists($by);
        // A helper who is not traveling can arrange rides too.
        $friend = $this->person('Helper');
        $this->share($c['trip'], $friend, Role::Editor);
        $this->actingAs($friend);
        $this->choose($katherines, 'start', 'rideshare')->assertOk();
        self::assertSame('Rideshare for Katherine to DEN', $this->ride($katherines, 'start')->title);
    }

    /** A day trip: the ride made for the arrival does not also count for the flight back that evening. */
    public function test_a_ride_for_one_flight_does_not_cover_another(): void
    {
        $c = $this->christmas();
        $day = $this->travels($c['trip'], 'Dana');
        $in = $this->plan($c['trip'], PlanKind::Flight, 'In', '2026-12-22 08:00', '2026-12-22 09:00', more: ['end_place' => 'EWR'], for: [$day]);
        $this->plan($c['trip'], PlanKind::Flight, 'Out', '2026-12-22 19:00', '2026-12-22 20:00', more: ['start_place' => 'EWR'], for: [$day]);
        $this->actingAs($c['mary']);
        $this->choose($in, 'end', 'driver', ['driver_id' => $c['travelers']['mary']->id])->assertOk();
        self::assertContains('Dana has no ride to EWR on Tuesday, Dec 22.', array_column($this->itinerary($c['mary'], $c['trip'])['gaps'], 'message'));
    }
}
