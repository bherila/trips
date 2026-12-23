<?php

namespace Tests\Feature\Trips;

use App\Domain\Merged\MergedView;
use App\Domain\Plans\PlanKind;
use App\Models\Plan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class MergedViewTest extends TestCase
{
    use BuildsTrips;
    use RefreshDatabase;

    public function test_it_lines_up_the_family_christmas(): void
    {
        $c = $this->christmas();
        $view = MergedView::build($c['benjamin'], $c['merged']);

        $names = array_column($view['lanes'], 'name');
        self::assertEqualsCanonicalizing(['Benjamin', 'Katherine', 'Mary'], $names);
        self::assertSame('Everyone is together from Wednesday, Dec 23 to Sunday, Dec 27.', $view['together']);
        self::assertSame(['Sun, Dec 20', 'Mon to Tue', 'Wed, Dec 23', 'Thu, Dec 24', 'Fri, Dec 25', 'Sat, Dec 26', 'Sun, Dec 27'], array_column($view['blocks'], 'label'));

        $rows = collect($view['blocks'])->flatMap(fn (array $b): array => $b['rows'])->keyBy('plan.title');
        // The pickup is one card across Mary and Katherine, whose columns are neighbours.
        self::assertSame(2, $rows['Mary picks up Katherine']['span']);
        self::assertTrue($rows['Christmas Eve dinner']['everyone']);
        self::assertSame(3, $rows['Christmas Eve dinner']['span']);
        self::assertSame('8:00 AM PST to 4:25 PM EST', $rows['United 1234']['plan']['when']);

        $here = fn (string $title): array => array_combine($names, $rows[$title]['here']);
        self::assertFalse($here('Mary picks up Katherine')['Benjamin']);
        self::assertTrue($here('Mary picks up Katherine')['Katherine']);
        self::assertTrue($here('Christmas Eve dinner')['Benjamin']);
        // On the quiet days Katherine has arrived and Benjamin has not.
        self::assertSame(['Benjamin' => false, 'Katherine' => true, 'Mary' => true], collect($names)->combine($view['blocks'][1]['here'])->sortKeys()->all());
    }

    public function test_it_says_who_has_no_ride_until_someone_offers_or_none_is_needed(): void
    {
        $c = $this->christmas();
        $gaps = MergedView::build($c['mary'], $c['merged'])['gaps'];
        self::assertSame(['Benjamin has no ride from EWR on Wednesday, Dec 23.', 'Benjamin has no ride to EWR on Sunday, Dec 27.'], array_column($gaps, 'message'));
        self::assertTrue($gaps[0]['can_drive']);
        self::assertFalse($gaps[0]['can_dismiss']);

        $url = "/merged/{$c['merged']->id}/rides";
        $this->actingAs($c['mary'])->postJson($url, ['plan_id' => $c['flight']->id, 'edge' => 'end'])->assertCreated();
        $ride = Plan::query()->where('follows_plan_id', $c['flight']->id)->firstOrFail();
        self::assertSame($c['trips']['mary']->id, $ride->trip_id);
        self::assertSame('Mary picks up Benjamin', $ride->title);
        self::assertSame('2026-12-23 16:50', $ride->starts_local->format('Y-m-d H:i'));
        $this->actingAs($c['mary'])->postJson($url, ['plan_id' => $c['flight']->id, 'edge' => 'end'])->assertJsonValidationErrors('plan');

        $this->actingAs($c['benjamin'])->postJson("/plans/{$gaps[1]['plan_id']}/no-ride-needed")->assertOk();
        self::assertSame([], MergedView::build($c['mary'], $c['merged']->refresh())['gaps']);
    }

    public function test_a_ride_moves_with_its_flight_until_its_driver_picks_a_time(): void
    {
        $c = $this->christmas();
        $this->actingAs($c['mary'])->postJson("/merged/{$c['merged']->id}/rides", ['plan_id' => $c['flight']->id, 'edge' => 'end'])->assertCreated();
        $ride = Plan::query()->where('follows_plan_id', $c['flight']->id)->firstOrFail();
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

        $this->actingAs($c['mary'])->putJson("/plans/{$ride->id}", $this->planInput(['kind' => 'ride', 'title' => $ride->title, 'start_date' => '2026-12-24', 'start_time' => '01:00', 'travelers' => [$c['trips']['benjamin']->id]]))->assertOk();
        self::assertNull($ride->refresh()->follows_plan_id);
    }

    /** The same rule wherever a trip leaves: taken out, or its last merged trip deleted. */
    public function test_a_ride_keeps_only_people_who_still_share_a_merged_trip(): void
    {
        $c = $this->christmas();
        $this->actingAs($c['mary'])->postJson("/merged/{$c['merged']->id}/rides", ['plan_id' => $c['flight']->id, 'edge' => 'end'])->assertCreated();
        $ride = Plan::query()->where('follows_plan_id', $c['flight']->id)->firstOrFail();
        $pickup = Plan::query()->where('title', 'Mary picks up Katherine')->firstOrFail();
        $second = $this->merge($c['mary'], $c['trips']['mary'], $c['trips']['katherine']);
        $riders = fn (Plan $p): array => $p->travelers()->pluck('trips.id')->all();

        $this->actingAs($c['benjamin'])->deleteJson("/merged/{$c['merged']->id}/trips/{$c['trips']['katherine']->id}")->assertNoContent();
        self::assertSame([$c['trips']['katherine']->id], $riders($pickup), 'Another merged trip still has them both.');
        $this->deleteJson("/merged/{$c['merged']->id}/trips/{$c['trips']['benjamin']->id}")->assertNoContent();
        self::assertSame([], $riders($ride));
        self::assertNull($ride->refresh()->follows_plan_id);
        // The driver can still change it.
        $this->actingAs($c['mary'])->putJson("/plans/{$ride->id}", $this->planInput(['kind' => 'ride', 'title' => 'Airport run']))->assertOk();

        $this->deleteJson("/merged/{$second->id}")->assertNoContent();
        self::assertSame([], $riders($pickup));
        self::assertTrue($pickup->exists());
    }

    public function test_a_ride_needs_an_arrival_time_and_a_trip_of_ones_own(): void
    {
        $c = $this->christmas();
        $c['flight']->update(['end_has_time' => false]);
        self::assertFalse(MergedView::build($c['mary'], $c['merged'])['gaps'][0]['can_drive']);
        $url = "/merged/{$c['merged']->id}/rides";
        $this->actingAs($c['mary'])->postJson($url, ['plan_id' => $c['flight']->id, 'edge' => 'end'])->assertJsonValidationErrors(['plan' => 'arrival time']);

        $friend = $this->person('Friend');
        $this->share($c['merged'], $friend);
        $this->actingAs($friend)->postJson($url, ['plan_id' => $c['flight']->id, 'edge' => 'start'])->assertJsonValidationErrors(['plan' => 'your own trip']);
    }

    public function test_people_whose_visits_only_share_a_date_are_not_together(): void
    {
        $c = $this->christmas();
        $this->plan($c['trips']['katherine'], PlanKind::Flight, 'Home', '2026-12-23 09:00', '2026-12-23 11:30');
        self::assertNull(MergedView::build($c['mary'], $c['merged'])['together']);
        Plan::query()->where('title', 'Home')->delete();
        $this->plan($c['trips']['katherine'], PlanKind::Flight, 'Home', '2026-12-23 20:00', '2026-12-23 23:00');
        self::assertSame('Everyone is together on Wednesday, Dec 23.', MergedView::build($c['mary'], $c['merged']->fresh() ?? $c['merged'])['together']);
    }

    public function test_a_date_without_a_time_is_the_whole_day_not_midnight(): void
    {
        $c = $this->christmas();
        $home = Plan::query()->where('title', 'United 1235')->firstOrFail();
        $home->update(['start_has_time' => false, 'starts_local' => '2026-12-27 00:00:00', 'starts_at' => '2026-12-27 05:00:00']);
        $this->plan($c['merged'], PlanKind::Event, 'Brunch', '2026-12-27 11:00');
        $this->plan($c['trips']['katherine'], PlanKind::Flight, 'Late', '2026-12-27 08:00', '2026-12-27 10:00');
        Plan::query()->where('title', 'United 567')->delete();
        $view = MergedView::build($c['mary'], $c['merged']);

        $brunch = collect($view['blocks'])->flatMap(fn (array $b): array => $b['rows'])->firstWhere('plan.title', 'Brunch');
        self::assertTrue(array_combine(array_column($view['lanes'], 'name'), $brunch['here'] ?? [])['Benjamin']);

        // Any ride that day will do, and only that day.
        $toEwr = 'Benjamin has no ride to EWR on Sunday, Dec 27.';
        $ride = $this->plan($c['trips']['benjamin'], PlanKind::Ride, 'Taxi', '2026-12-26 20:00');
        self::assertContains($toEwr, array_column(MergedView::build($c['mary'], $c['merged'])['gaps'], 'message'));
        $ride->delete();
        $this->plan($c['trips']['benjamin'], PlanKind::Ride, 'Taxi', '2026-12-27 14:00');
        self::assertNotContains($toEwr, array_column(MergedView::build($c['mary'], $c['merged'])['gaps'], 'message'));
    }

    public function test_a_rental_car_counts_only_while_it_is_held(): void
    {
        $c = $this->christmas();
        // The flight home is at 17:00 on the 27th.
        foreach (['2026-12-26 18:00' => true, '2026-12-27 14:00' => false, '2026-12-26' => true, '2026-12-27' => false] as $return => $missing) {
            $car = $this->plan($c['trips']['benjamin'], PlanKind::Car, 'Rental', '2026-12-23 17:00', $return);
            $gaps = array_column(MergedView::build($c['mary'], $c['merged'])['gaps'], 'message');
            self::assertSame($missing, in_array('Benjamin has no ride to EWR on Sunday, Dec 27.', $gaps, true), "Returned {$return}");
            $car->delete();
        }
    }

    public function test_a_connection_is_one_journey(): void
    {
        $c = $this->christmas();
        $this->plan($c['trips']['mary'], PlanKind::Flight, 'First leg', '2026-12-20 06:00', '2026-12-20 09:00', 'America/New_York', ['end_place' => 'ORD']);
        $this->plan($c['trips']['mary'], PlanKind::Flight, 'Second leg', '2026-12-20 10:30', '2026-12-20 13:00', 'America/New_York', ['end_place' => 'EWR']);

        $mary = array_filter(MergedView::build($c['mary'], $c['merged'])['gaps'], fn (array $g): bool => $g['name'] === 'Mary');
        self::assertSame([], $mary, 'Nobody has to collect Mary from the connection, and her own ride at 15:05 covers EWR.');
    }

    public function test_the_number_of_queries_does_not_grow_with_travelers_or_plans(): void
    {
        $c = $this->christmas();
        $count = function () use ($c): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            MergedView::build($c['benjamin'], $c['merged']->fresh() ?? $c['merged']);

            return count(DB::getQueryLog());
        };
        $before = $count();
        foreach (['Ann', 'Bob', 'Cy'] as $name) {
            $trip = $this->trip($this->person($name));
            $c['merged']->trips()->attach($trip->id);
            $this->plan($trip, PlanKind::Flight, "{$name}'s flight", '2026-12-21 09:00', '2026-12-21 12:00');
        }
        self::assertSame($before, $count());
    }
}
